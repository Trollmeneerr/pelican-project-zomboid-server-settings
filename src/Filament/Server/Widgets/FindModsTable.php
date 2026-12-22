<?php

namespace ZomboidConfigManager\Filament\Server\Widgets;

use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\LengthAwarePaginator;
use Throwable;
use ZomboidConfigManager\Support\LabeledActions;
use ZomboidConfigManager\Workshop\SteamWorkshop;

/** Tab 1: search the Workshop. Everything added here joins the test queue. Ported from Tevo's plugin (MIT). */
class FindModsTable extends ModsTableBase
{
    protected const PZ_TAGS = [
        'Animations', 'Balance', 'Building', 'Clothing/Armor', 'Food', 'Framework',
        'Hardmode', 'Interface', 'Items', 'Language/Translation', 'Literature', 'Map',
        'Military', 'Misc', 'Models', 'Multiplayer', 'Pop Culture', 'Realistic',
        'Silly/Fun', 'Textures', 'Traits', 'Vehicles', 'Weapons',
    ];

    protected static function hasKey(): bool
    {
        return filled(config('zomboid-config-manager.steam_api_key'));
    }

    public function table(Table $table): Table
    {
        $this->getData();

        return $table
            ->heading('1 · ' . static::t('sections.find'))
            ->description(fn () => $this->readError ?? (static::hasKey() ? static::t('sections.find_desc') : static::t('notifications.search_needs_key') . ' "Add by URL/ID" and "Import collection" work without it.'))
            ->records(function (?string $search, int $page, ?array $filters = null) {
                if (! static::hasKey()) {
                    return new LengthAwarePaginator([], 0, 10, $page);
                }
                $filters ??= [];
                try {
                    $tags = array_values(array_filter([$filters['build']['value'] ?? null, $filters['category']['value'] ?? null]));
                    $result = $this->steam()->search($search, $page, 10, $filters['sort']['value'] ?? 'auto', (int) (($filters['period']['value'] ?? null) ?: 7), $tags);

                    return new LengthAwarePaginator($result['items'], $result['total'], 10, $page);
                } catch (Throwable $e) {
                    report($e);
                    Notification::make()->title(static::t('notifications.search_unavailable'))->body(static::t('notifications.steam_error_body'))->danger()->send();

                    return new LengthAwarePaginator([], 0, 10, $page);
                }
            })
            ->paginated([10])
            ->stackedOnMobile()
            ->columns([
                ImageColumn::make('preview_url')->label(''),
                TextColumn::make('title')
                    ->label(static::t('columns.mod'))
                    ->searchable()
                    ->weight('semibold')
                    ->wrap()
                    ->description(fn (array $record): string => mb_strimwidth((string) ($record['short_description'] ?? ''), 0, 121, '…')),
                TextColumn::make('score')
                    ->label(static::t('columns.rating'))
                    ->color('warning')
                    ->state(function (array $record): string {
                        if (($record['votes'] ?? 0) < 1 || ! isset($record['score'])) {
                            return '—';
                        }
                        $stars = max(0, min(5, (int) round(((float) $record['score']) * 5)));

                        return str_repeat('★', $stars) . str_repeat('☆', 5 - $stars);
                    })
                    ->description(fn (array $record) => ($record['votes'] ?? 0) > 0 ? static::t('columns.votes', ['count' => number_format($record['votes'])]) : null),
                TextColumn::make('subscriptions')
                    ->label(static::t('columns.subscribers'))
                    ->state(fn (array $record) => isset($record['subscriptions']) ? static::compactNumber((int) $record['subscriptions']) : '—'),
                TextColumn::make('time_updated')
                    ->label(static::t('columns.updated'))
                    ->state(fn (array $record) => isset($record['time_updated']) ? Carbon::createFromTimestamp($record['time_updated'])->diffForHumans() : '—'),
            ])
            ->recordUrl(fn (array $record) => static::workshopUrl($record), true)
            ->filters([
                SelectFilter::make('sort')->label(static::t('filters.sort'))->options([
                    'trend' => static::t('filters.sort_trend'),
                    'relevance' => static::t('filters.sort_relevance'),
                    'newest' => static::t('filters.sort_newest'),
                    'top' => static::t('filters.sort_top'),
                    'subscribed' => static::t('filters.sort_subscribed'),
                    'updated' => static::t('filters.sort_updated'),
                ]),
                SelectFilter::make('period')->label(static::t('filters.period'))->options([
                    '1' => static::t('filters.period_day'),
                    '7' => static::t('filters.period_week'),
                    '30' => static::t('filters.period_month'),
                    '365' => static::t('filters.period_year'),
                ]),
                SelectFilter::make('build')->label(static::t('filters.build'))->options(['Build 42' => 'Build 42', 'Build 41' => 'Build 41']),
                SelectFilter::make('category')->label(static::t('filters.category'))->options(array_combine(self::PZ_TAGS, self::PZ_TAGS))->searchable(),
            ], layout: FiltersLayout::AboveContentCollapsible)
            ->deferFilters(false)
            ->recordActions(LabeledActions::row([
                Action::make('add')
                    ->label(static::t('row.add'))
                    ->icon('tabler-plus')
                    ->color('success')
                    ->visible(fn (array $record) => $this->canWrite() && ! $this->isOffline() && $this->findIndex((string) $record['workshop_id']) === null)
                    ->action(fn (array $record) => $this->addWorkshopItem([
                        'workshop_id' => (string) $record['workshop_id'],
                        'title' => (string) ($record['title'] ?? ''),
                        'preview_url' => $record['preview_url'] ?? null,
                    ] + (isset($record['description']) ? ['description' => (string) $record['description']] : []))),
                Action::make('already_added')
                    ->label(static::t('row.in_list'))
                    ->icon('tabler-check')
                    ->color('success')
                    ->disabled()
                    ->visible(fn (array $record) => $this->findIndex((string) $record['workshop_id']) !== null),
            ]))
            ->headerActions(LabeledActions::row([
                Action::make('add_by_url')
                    ->label(static::t('actions.add_by_url'))
                    ->icon('tabler-link-plus')
                    ->visible(fn () => $this->canWrite() && ! $this->isOffline())
                    ->schema([
                        TextInput::make('input')
                            ->label(static::t('forms.url_label'))
                            ->placeholder('https://steamcommunity.com/sharedfiles/filedetails/?id=2875848298')
                            ->required()
                            ->maxLength(300),
                    ])
                    ->action(function (array $data) {
                        $this->guardWrite();
                        $workshopId = SteamWorkshop::parseWorkshopId((string) $data['input']);
                        if (! $workshopId) {
                            Notification::make()->title(static::t('notifications.invalid_url'))->danger()->send();

                            return;
                        }
                        try {
                            $this->addWorkshopItem(['workshop_id' => $workshopId]);
                        } catch (Throwable $e) {
                            report($e);
                            Notification::make()->title(static::t('notifications.steam_error'))->body(static::t('notifications.steam_error_body'))->danger()->send();
                        }
                    }),
                Action::make('import_collection')
                    ->label(static::t('actions.import_collection'))
                    ->icon('tabler-stack-2')
                    ->color('gray')
                    ->visible(fn () => $this->canWrite() && ! $this->isOffline())
                    ->schema([
                        TextInput::make('input')->label(static::t('forms.collection_label'))->required()->maxLength(300),
                    ])
                    ->action(function (array $data) {
                        $this->guardWrite();
                        $collectionId = SteamWorkshop::parseWorkshopId((string) $data['input']);
                        if (! $collectionId) {
                            Notification::make()->title(static::t('notifications.invalid_url'))->danger()->send();

                            return;
                        }
                        try {
                            $children = $this->steam()->collectionChildren($collectionId);
                            if ($children === []) {
                                Notification::make()->title(static::t('notifications.collection_empty'))->warning()->send();

                                return;
                            }
                            $details = $this->steam()->details($children);
                            $added = 0;
                            foreach ($children as $childId) {
                                if ($this->findIndex($childId) === null) {
                                    $this->addWorkshopItem($details[$childId] ?? ['workshop_id' => $childId], notify: false);
                                    $added++;
                                }
                            }
                            Notification::make()->title(static::t('notifications.collection_imported', ['count' => $added]))->success()->send();
                        } catch (Throwable $e) {
                            report($e);
                            Notification::make()->title(static::t('notifications.steam_error'))->body(static::t('notifications.steam_error_body'))->danger()->send();
                        }
                    }),
            ]));
    }
}
