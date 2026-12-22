<?php

namespace ZomboidConfigManager\Filament\Server\Widgets;

use App\Models\Server;
use App\Repositories\Daemon\DaemonServerRepository;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Throwable;
use ZomboidConfigManager\Support\LabeledActions;
use ZomboidConfigManager\Services\SaveRepository;
use ZomboidConfigManager\Support\Access;
use ZomboidConfigManager\Workshop\ModList;

/**
 * Tab 2: the test queue. New mods wait here, can be tried on a separate test (staging) server, and join the
 * server's list when approved. Ported from Tevo's plugin (MIT); the test server must be a Zomboid server the
 * user may change files on, and its ini is written for the save it boots.
 */
class TestModsTable extends ModsTableBase
{
    public function table(Table $table): Table
    {
        $hml = $this->hmlServer();

        $this->getData();

        return $table
            ->heading('2 · ' . static::t('sections.test'))
            ->description(fn () => $this->readError ?? ($hml !== null ? static::t('queue.hml_configured', ['server' => $hml->name]) : static::t('queue.hml_missing')))
            ->records(function (?string $search) {
                $mods = static::filterBySearch($this->candidates(), $search);
                foreach ($mods as $index => $entry) {
                    $mods[$index]['position'] = $index;
                }

                return $mods;
            })
            ->paginated(false)
            ->stackedOnMobile()
            ->columns([
                ImageColumn::make('preview_url')->label(''),
                TextColumn::make('title')
                    ->label(static::t('columns.mod'))
                    ->searchable()
                    ->weight('semibold')
                    ->wrap()
                    ->description(fn (array $record): string => static::t('columns.workshop', ['id' => $record['workshop_id']])),
                TextColumn::make('selected_mod_ids')->label(static::t('columns.mod_ids'))->badge()->color('gray')->wrap()->placeholder(static::t('columns.none_detected')),
                TextColumn::make('test_status')
                    ->label(static::t('columns.test_status'))
                    ->badge()
                    ->state(fn (array $record) => $this->isUnderTest($record) ? static::t('queue.status_testing', ['time' => $this->lastTestTime()]) : static::t('queue.status_untested'))
                    ->color(fn (array $record) => $this->isUnderTest($record) ? 'info' : 'gray'),
            ])
            ->recordUrl(fn (array $record) => static::workshopUrl($record), true)
            ->recordActions([
                ...LabeledActions::row([Action::make('approve')
                    ->label(static::t('row.approve_short'))
                    ->icon('tabler-rosette-discount-check')
                    ->color('success')
                    ->tooltip(static::t('row.approve'))
                    ->visible(fn () => $this->canWrite())
                    ->requiresConfirmation()
                    ->modalHeading(static::t('modals.approve_heading'))
                    ->modalDescription(fn (array $record) => static::t('modals.approve_description', ['title' => $record['title']]))
                    ->action(function (array $record) {
                        $this->guardWrite();
                        $data = $this->getData();
                        $index = $this->findIndex((string) $record['workshop_id']);
                        if ($index === null) {
                            return;
                        }
                        unset($data['mods'][$index]['status']);
                        $data['mods'][$index]['enabled'] = true;
                        $data['mods'][$index]['approved_at'] = now()->toIso8601String();
                        $this->saveData($data);
                        Notification::make()->title(static::t('notifications.approved'))->body(static::t('notifications.approved_body', ['title' => $record['title']]))->success()->send();
                    })]),
                $this->moveUpAction(),
                $this->moveDownAction(true),
                $this->moreMenu([
                    $this->editIdsAction(),
                    $this->rescanAction(),
                    Action::make('reject')
                    ->label(static::t('row.reject_short'))
                    ->icon('tabler-trash')
                    ->color('danger')
                    ->tooltip(static::t('row.reject'))
                    ->visible(fn () => $this->canWrite() && ! $this->isOffline())
                    ->requiresConfirmation()
                    ->modalHeading(static::t('modals.reject_heading'))
                    ->modalDescription(fn (array $record) => static::t('modals.reject_description', ['title' => $record['title']]))
                    ->action(function (array $record) {
                        $this->guardWrite();
                        $workshopId = (string) $record['workshop_id'];
                        $data = $this->getData();
                        $index = $this->findIndex($workshopId);
                        if ($index === null) {
                            return;
                        }
                        unset($data['mods'][$index]);
                        $this->saveData($data);
                        $cleaned = $this->cleanupOnHml($workshopId);
                        Notification::make()->title(static::t('notifications.rejected'))->body(static::t($cleaned ? 'notifications.rejected_body' : 'notifications.rejected_body_no_hml', ['title' => $record['title']]))->success()->send();
                    }),
                ]),
            ])
            ->headerActions(LabeledActions::row([
                Action::make('start_hml')
                    ->label(static::t('actions.start_hml'))
                    ->icon('tabler-player-play')
                    ->visible(fn () => ($hml = $this->hmlServer()) !== null && Access::allows($hml, auth()->user(), ['control.start']))
                    ->action(function () {
                        $hml = $this->hmlServer();
                        abort_unless($hml !== null && Access::allows($hml, auth()->user(), ['control.start']), 403);
                        try {
                            app(DaemonServerRepository::class)->setServer($hml)->power('start');
                            Notification::make()->title(static::t('notifications.hml_starting', ['server' => $hml->name]))->body(static::t('notifications.hml_starting_body'))->success()->send();
                        } catch (Throwable $e) {
                            report($e);
                            Notification::make()->title(static::t('notifications.hml_start_failed'))->body('The node did not accept the start command.')->danger()->send();
                        }
                    }),
                $this->configureHmlAction('configure_hml'),
                Action::make('test_hml')
                    ->label(static::t('actions.test_hml'))
                    ->icon('tabler-flask')
                    ->color('warning')
                    ->visible(fn () => $this->canTestOn($this->hmlServer()) && count($this->candidates()) > 0)
                    ->requiresConfirmation()
                    ->modalHeading(static::t('modals.test_hml_heading'))
                    ->modalDescription(fn () => static::t('modals.test_hml_description', ['count' => count($this->candidates()), 'server' => $this->hmlServer()?->name ?? '?']))
                    ->action(fn () => $this->sendToTestServer()),
            ]))
            ->emptyStateHeading(static::t('queue.empty_heading'))
            ->emptyStateDescription(static::t('queue.empty_description'))
            ->emptyStateActions(LabeledActions::row([
                $this->configureHmlAction('configure_hml_empty')->button()->visible(fn () => $this->canWrite() && $this->hmlServer() === null),
            ]));
    }

    /** Sending a test writes the test server's list and ini and restarts it. */
    protected function canTestOn(?Server $hml): bool
    {
        return $hml !== null && $this->canWrite() && ! $this->isOffline() && ! $this->offlineFiles()->offline($hml) && Access::allows($hml, auth()->user(), ['file.create', 'file.update', 'control.restart']);
    }

    protected function sendToTestServer(): void
    {
        $this->guardWrite();
        $hml = $this->hmlServer();
        abort_unless($this->canTestOn($hml), 403);
        $candidates = $this->candidates();
        if ($candidates === []) {
            Notification::make()->title(static::t('notifications.no_candidates'))->warning()->send();

            return;
        }

        try {
            // The test server gets the active list plus the candidates, in load order.
            $data = $this->getData();
            $hmlMods = [];
            foreach ($data['mods'] as $entry) {
                if (static::isCandidate($entry)) {
                    $entry['enabled'] = true;
                }
                unset($entry['status'], $entry['approved_at']);
                $hmlMods[] = $entry;
            }
            // Only the test server's ini lists change: its own mod list file (if it manages mods) stays as it is.
            $hmlSave = app(SaveRepository::class)->eggSaveName($hml);
            $this->modList()->writeIniLists($hml, $hmlSave, ModList::plan(['mods' => $hmlMods, 'extra_mod_ids' => $data['extra_mod_ids']]));
            $this->offlineSync()->send($hml); // only does something when that server had changes waiting
            app(DaemonServerRepository::class)->setServer($hml)->power('restart');

            $data['homologation']['last_test'] = [
                'at' => now()->toIso8601String(),
                'workshop_ids' => array_map(fn ($e) => (string) $e['workshop_id'], $candidates),
            ];
            $this->saveData($data);
            Notification::make()->title(static::t('notifications.test_sent', ['server' => $hml->name]))->body(static::t('notifications.test_sent_body', ['count' => count($candidates)]))->success()->persistent()->send();
        } catch (Throwable $e) {
            report($e);
            Notification::make()->title(static::t('notifications.test_failed'))->body($e instanceof \RuntimeException ? $e->getMessage() : 'The test server did not accept the change.')->danger()->send();
        }
    }

    /** Takes a rejected candidate off the test server: out of its list and ini, and its files deleted. Best effort. */
    protected function cleanupOnHml(string $workshopId): bool
    {
        $hml = $this->hmlServer();
        if ($hml === null) {
            return false;
        }
        try {
            // Take the item out of the test server's ini lists (only those), then delete its files there.
            $hmlSave = app(SaveRepository::class)->eggSaveName($hml);
            try {
                $lists = $this->modList()->readIni($hml, $hmlSave);
                $data = $this->getData();
                $entry = $data['mods'][$this->findIndex($workshopId) ?? -1] ?? null;
                $drop = array_map('strtolower', $entry ? ModList::entryModIds($entry) : []);
                if (in_array($workshopId, $lists['workshop_ids'], true)) {
                    $this->modList()->writeIniLists($hml, $hmlSave, [
                        'workshop_ids' => array_values(array_diff($lists['workshop_ids'], [$workshopId])),
                        'mod_ids' => array_values(array_filter($lists['mod_ids'], fn ($id) => ! in_array(strtolower($id), $drop, true))),
                    ]);
                }
            } catch (Throwable) {
                // The test server never booted (no ini yet): nothing to take out.
            }

            return $this->modList()->safeToDeleteFiles($hml, $hmlSave, $workshopId) && $this->deleteModFiles($hml, $workshopId);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    protected function isUnderTest(array $record): bool
    {
        $last = $this->getData()['homologation']['last_test'] ?? null;

        return $last !== null && in_array((string) $record['workshop_id'], $last['workshop_ids'] ?? [], true);
    }

    protected function lastTestTime(): string
    {
        $at = $this->getData()['homologation']['last_test']['at'] ?? null;
        try {
            return $at ? Carbon::parse($at)->diffForHumans() : '?';
        } catch (Throwable) {
            return '?';
        }
    }
}
