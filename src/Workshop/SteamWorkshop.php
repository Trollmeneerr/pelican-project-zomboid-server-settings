<?php

namespace ZomboidConfigManager\Workshop;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Steam Workshop lookups for Project Zomboid.
 *
 * Adapted from "Zomboid Workshop Mods" by Tevo (MIT) and "Project Zomboid Mod Manager" by WildBrianNL (MIT):
 * details are batched 50 ids per call and cached, and after a failed fetch Steam is left alone for ten minutes
 * so an outage degrades to "no information" instead of a retry storm.
 */
class SteamWorkshop
{
    public const PZ_APP_ID = 108600;

    private const DETAILS = 'https://api.steampowered.com/ISteamRemoteStorage/GetPublishedFileDetails/v1/';

    private const COLLECTION = 'https://api.steampowered.com/ISteamRemoteStorage/GetCollectionDetails/v1/';

    private const QUERY = 'https://api.steampowered.com/IPublishedFileService/QueryFiles/v1/';

    private const BACKOFF_KEY = 'zcm:steam:backoff';

    private const BACKOFF_SECONDS = 600;

    private const CACHE_HOURS = 12;

    /** Ids Steam answered about but does not know (deleted or private) are not asked about again for a while. */
    private const GONE_SECONDS = 21600;

    private bool $incomplete = false;

    /** Accepts a Workshop URL ("...?id=123"), or a bare id. */
    public static function parseWorkshopId(string $input): ?string
    {
        $input = trim($input);
        if (preg_match('/^\d{6,}$/', $input)) {
            return $input;
        }
        if (preg_match('/[?&]id=(\d{6,})/', $input, $m)) {
            return $m[1];
        }

        return null;
    }

    /**
     * Mod ids advertised in an item description ("Mod ID: XYZ"), with Steam BBCode stripped first.
     *
     * @return array<int, string>
     */
    public static function extractModIds(string $description): array
    {
        $text = preg_replace('/\[\/?[a-z*][^\]]*\]/i', ' ', $description) ?? $description;
        preg_match_all('/Mod\s*ID\s*[:=]\s*([A-Za-z0-9_.\-\' ]+?)(?=[\r\n;,]|Mod\s*ID|Workshop\s*ID|Map\s*Folder|$)/i', $text, $m);
        $ids = array_filter(array_map('trim', $m[1] ?? []), fn ($id) => $id !== '' && strlen($id) <= 100);

        return array_values(array_unique($ids));
    }

    /**
     * Details per Workshop item, keyed by id. Unknown or unreachable items are simply absent.
     *
     * @param  array<int, string>  $ids
     * @param  ?int  $maxAgeSeconds  refetch cached entries older than this (0 = always refetch)
     * @return array<string, array{workshop_id: string, title: string, description: string, preview_url: ?string, time_updated: ?int}>
     */
    public function details(array $ids, ?int $maxAgeSeconds = null): array
    {
        $ids = array_values(array_unique(array_filter(array_map('strval', $ids))));
        $this->incomplete = false;
        $out = [];
        $missing = [];

        foreach ($ids as $id) {
            $cached = Cache::get("zcm:steam:{$id}");
            $fresh = is_array($cached) && ($maxAgeSeconds === null || time() - (int) ($cached['fetched_at'] ?? 0) <= $maxAgeSeconds);
            if ($fresh) {
                $out[$id] = $cached['meta'];
            } elseif (! Cache::get("zcm:steam:gone:{$id}")) {
                $missing[] = $id;
            }
        }

        if ($missing && Cache::get(self::BACKOFF_KEY)) {
            $this->incomplete = true;

            return $out + $this->staleFor($missing);
        }

        $chunks = array_chunk($missing, 50);
        foreach ($chunks as $i => $chunk) {
            $fetched = $this->fetchDetails($chunk);
            if ($fetched === null) {
                // Steam did not answer: back off, and serve what is cached for the rest.
                $this->incomplete = true;
                Cache::put(self::BACKOFF_KEY, true, now()->addSeconds(self::BACKOFF_SECONDS));
                foreach (array_slice($chunks, $i) as $rest) {
                    $out += $this->staleFor($rest);
                }

                return $out;
            }
            foreach ($fetched as $id => $meta) {
                Cache::put("zcm:steam:{$id}", ['meta' => $meta, 'fetched_at' => time()], now()->addHours(self::CACHE_HOURS));
                $out[$id] = $meta;
            }
            foreach (array_diff($chunk, array_keys($fetched)) as $id) {
                Cache::put("zcm:steam:gone:{$id}", true, now()->addSeconds(self::GONE_SECONDS));
            }
        }

        return $out;
    }

    /** True when the last details() call answered some ids from stale cache or not at all. */
    public function degraded(): bool
    {
        return $this->incomplete;
    }

    public function clearBackoff(): void
    {
        Cache::forget(self::BACKOFF_KEY);
    }

    /**
     * Item ids of a collection, in collection order. No key needed.
     *
     * @return array<int, string>
     */
    public function collectionChildren(string $collectionId): array
    {
        $response = Http::asForm()->timeout(15)->post(self::COLLECTION, [
            'collectioncount' => 1,
            'publishedfileids[0]' => $collectionId,
        ])->throw()->json();

        $children = $response['response']['collectiondetails'][0]['children'] ?? [];
        usort($children, fn ($a, $b) => ($a['sortorder'] ?? 0) <=> ($b['sortorder'] ?? 0));

        return array_values(array_map(fn ($c) => (string) $c['publishedfileid'], $children));
    }

    /**
     * Searches the Project Zomboid Workshop. Needs the Steam Web API key.
     *
     * @param  string  $sort  auto|relevance|trend|newest|top|subscribed|updated
     * @param  array<int, string>  $tags
     * @return array{total: int, items: array<int, array<string, mixed>>}
     */
    public function search(?string $text, int $page = 1, int $perPage = 20, string $sort = 'auto', int $days = 7, array $tags = []): array
    {
        $key = (string) config('zomboid-config-manager.steam_api_key');
        if ($key === '') {
            throw new RuntimeException(trans('zomboid-config-manager::workshop.notifications.search_needs_key'));
        }

        $params = [
            'key' => $key,
            'appid' => self::PZ_APP_ID,
            'page' => $page,
            'numperpage' => $perPage,
            'return_previews' => true,
            'return_short_description' => true,
            'return_vote_data' => true,
            'query_type' => match ($sort) {
                'relevance' => 12,
                'trend' => 3,
                'newest' => 1,
                'top' => 0,
                'subscribed' => 9,
                'updated' => 21,
                default => filled($text) ? 12 : 3,
            },
            'days' => $days,
        ];
        if (filled($text)) {
            $params['search_text'] = $text;
        }
        foreach (array_values($tags) as $i => $tag) {
            $params["requiredtags[$i]"] = $tag;
        }
        if (count($tags) > 1) {
            $params['match_all_tags'] = true;
        }

        $response = Http::timeout(15)->get(self::QUERY, $params)->throw()->json();

        $items = [];
        foreach ($response['response']['publishedfiledetails'] ?? [] as $item) {
            $items[] = [
                'workshop_id' => (string) $item['publishedfileid'],
                'title' => $item['title'] ?? ('Item ' . $item['publishedfileid']),
                'short_description' => $item['short_description'] ?? '',
                'preview_url' => $item['preview_url'] ?? null,
                'score' => isset($item['vote_data']['score']) ? (float) $item['vote_data']['score'] : null,
                'votes' => (int) ($item['vote_data']['votes_up'] ?? 0) + (int) ($item['vote_data']['votes_down'] ?? 0),
                'subscriptions' => isset($item['subscriptions']) ? (int) $item['subscriptions'] : null,
                'time_updated' => isset($item['time_updated']) ? (int) $item['time_updated'] : null,
            ];
        }

        return ['total' => (int) ($response['response']['total'] ?? count($items)), 'items' => $items];
    }

    /** @return ?array<string, array<string, mixed>> null when Steam did not answer */
    private function fetchDetails(array $ids): ?array
    {
        if ($ids === []) {
            return [];
        }
        $params = ['itemcount' => count($ids)];
        foreach (array_values($ids) as $i => $id) {
            $params["publishedfileids[$i]"] = $id;
        }

        try {
            $json = Http::asForm()->timeout(10)->post(self::DETAILS, $params)->json();
        } catch (Throwable) {
            return null;
        }
        if (! is_array($json) || ! isset($json['response']['publishedfiledetails'])) {
            return null;
        }

        $out = [];
        foreach ($json['response']['publishedfiledetails'] as $item) {
            $id = (string) ($item['publishedfileid'] ?? '');
            if ($id === '' || (int) ($item['result'] ?? 0) !== 1) {
                continue;
            }
            $out[$id] = [
                'workshop_id' => $id,
                'title' => (string) ($item['title'] ?? "Item {$id}"),
                'description' => (string) ($item['description'] ?? ''),
                'preview_url' => $item['preview_url'] ?? null,
                'time_updated' => isset($item['time_updated']) ? (int) $item['time_updated'] : null,
            ];
        }

        return $out;
    }

    /** @return array<string, array<string, mixed>> whatever the cache still holds, however old */
    private function staleFor(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            $cached = Cache::get("zcm:steam:{$id}");
            if (is_array($cached) && is_array($cached['meta'] ?? null)) {
                $out[$id] = $cached['meta'];
            }
        }

        return $out;
    }
}
