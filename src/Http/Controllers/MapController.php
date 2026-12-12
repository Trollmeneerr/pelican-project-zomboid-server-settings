<?php

namespace ZomboidConfigManager\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/** Static files for the map picker, and the map's geometry (map_info.json + layer0.dzi, which the tile host serves without CORS). */
class MapController extends Controller
{
    private const ASSETS = [
        'leaflet.js' => 'application/javascript',
        'leaflet.css' => 'text/css',
        'pz-map.js' => 'application/javascript',
    ];

    public function asset(string $file): BinaryFileResponse
    {
        abort_unless(isset(self::ASSETS[$file]), 404);

        return response()->file(dirname(__DIR__, 3) . '/resources/dist/' . $file, [
            'Content-Type' => self::ASSETS[$file] . '; charset=utf-8',
            'Cache-Control' => 'public, max-age=604800',
        ]);
    }

    public function info(): JsonResponse
    {
        $base = rtrim((string) config('zomboid-config-manager.map.tiles_base'), '/');

        $info = Cache::remember('zcm:map-info:' . md5($base), now()->addDay(), function () use ($base) {
            $fallback = (array) config('zomboid-config-manager.map.fallback');
            try {
                $client = Http::connectTimeout(4)->timeout(8)->withHeaders(['Accept' => 'application/json, application/xml']);
                $meta = $client->get("{$base}/map_info.json")->throw()->json();
                $dzi = $client->get("{$base}/layer0.dzi")->throw()->body();

                preg_match('/TileSize="(\d+)"/', $dzi, $ts);
                preg_match('/Format="([a-z]+)"/i', $dzi, $fmt);
                $info = [
                    'w' => (int) ($meta['w'] ?? $fallback['w']),
                    'h' => (int) ($meta['h'] ?? $fallback['h']),
                    'x0' => (int) ($meta['x0'] ?? $fallback['x0']),
                    'y0' => (int) ($meta['y0'] ?? $fallback['y0']),
                    'sqr' => (int) ($meta['sqr'] ?? $fallback['sqr']),
                    'tileSize' => (int) ($ts[1] ?? $fallback['tileSize']),
                    'format' => strtolower($fmt[1] ?? $fallback['format']),
                ];
            } catch (Throwable) {
                $info = $fallback;
            }
            $info['maxLevel'] = (int) ceil(log(max($info['w'], $info['h']), 2));

            return $info;
        });

        return response()->json($info)->header('Cache-Control', 'private, max-age=3600');
    }
}
