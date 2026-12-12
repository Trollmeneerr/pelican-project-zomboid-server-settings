# Workshop Mods Page and Update Handling: Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Merge Tevo's "Zomboid Workshop Mods" into this plugin as a "Zomboid Mods" page (second in the
Zomboid sidebar). Add game auto-updates (5-minute warning) and mod update notices with an "Update mods now"
button. Then remove the separate plugin.

**Architecture:**
- Tevo's services and table widgets are ported into the `ZomboidConfigManager` namespace and rebuilt on
  `ServerFiles`/`SaveRepository`/`Access`, so ini writes always target the chosen save and permissions
  match the plugin.
- A new `Updates` module adapts WildBrianNL's detection ideas. The installed build and workshop item
  times come from SteamCMD's `.acf` files, the public build from api.steamcmd.net, and item times from
  Steam's batched details.
- A per-server state machine (`RestartFlow`) runs from a once-a-minute scheduled command.

**Tech Stack:** PHP 8.5, Laravel 13, Filament 5 (Pelican panel), Wings file and power API through
Pelican repositories.

**Spec:** `docs/superpowers/specs/2026-12-12-workshop-mods-merge-design.md`

## Global Constraints

- Plugin id stays `zomboid-config-manager`, namespace `ZomboidConfigManager\`. The version becomes
  **3.2.0** in `plugin.json` and `ZomboidConfigManagerPlugin::VERSION`.
- Sidebar order is fixed:
  - Zomboid (50)
  - **Zomboid Mods (51)**, slug `zomboid-mods`, icon `tabler-packages`
  - Zomboid Settings (52)
  - Zomboid Sandbox (53)
  - Zomboid Spawns (54)
- The per-server mod list file is `.zomboid-workshop.json` in the server root (Tevo's name, kept for
  compatibility).
- Update state goes to `storage/app/zomboid-config-manager/updates/server-<id>.json` on the panel.
- Defaults and ranges:
  - `game_auto` off
  - `warn_minutes` 5 (1–30)
  - `check_minutes` 5 (1–60)
  - countdown 10 s
  - verify grace 8 min, verify deadline 30 min
  - mod skew 300 s
  - minimum gap between automatic restarts 30 min
- Notification recipients: every root admin plus `$server->user` (owner), deduplicated by user id.
- Permissions:
  - view: `file.read-content`
  - change: `file.create` + `file.update`
  - delete files: also `file.delete`
  - restart / Update mods now: `control.restart`
  - set `AUTO_UPDATE`: owner or root admin
- Steam key: env `ZCM_STEAM_API_KEY`, config `zomboid-config-manager.steam_api_key`. Only search needs it.
- In-game messages, sent as `servermsg "<text>"` with `"` replaced by `'`:
  - "Server restarting in :minutes minutes for a :reason update"
  - "Server restarting in 1 minute"
  - "Restarting in :seconds"
  - "Update installed, welcome back"
- **English only.** Tevo's English strings are copied to `lang/en/workshop.php`, under translation
  namespace `zomboid-config-manager`.
- Never write when the ini read returns `''`. Never restart on unknown information. Never auto-restart
  twice for the same update.
- All container tests run against a copy in `/tmp/zcm-check`, with Wings writes and power stubbed.
  Nothing is written to BTBZomboid (#24) during development.

## Review Focus

1. **The ini read fails or is empty** (node down, file missing). Apply, undo and import must throw a clear
   error and write nothing. *Test in Task 2.*
2. **Steam or api.steamcmd.net unreachable, or returns garbage.** The check reports "could not check" and
   the flow stays idle, with no restart and no notification. *Test in Task 3.*
3. **The server never comes back, or the update isn't applied after a restart.** The flow goes to
   `failed`, switches `game_auto` off, notifies once and never restarts again. *Test in Task 3.*
4. **The same outdated mods across many ticks.** Exactly one notification. A new update (a different
   steam time) sends a new one. *Test in Task 3.*
5. **A subuser with only `file.read-content`.** They can see the page, but every write or restart action is
   hidden and refused server-side (`abort_unless`). *Test in Task 5's render check.*

---

### Task 1: Steam and manifest parsing

**Files:**
- Create: `src/Workshop/SteamWorkshop.php`
  - Port of Tevo's `SteamWorkshopService`. Details are cached 12 h per id. After a failed fetch there is a
    10-minute backoff in cache key `zcm:steam:backoff`.
- Create: `src/Updates/SteamManifests.php`
- Test: `tests/WorkshopParsingTest.php`, a standalone script in the style of `tests/PluginFeaturesTest.php`.

**Interfaces:**
- Produces:
  - `SteamWorkshop::PZ_APP_ID = 108600`
  - `static parseWorkshopId(string): ?string`
  - `static extractModIds(string): array`
  - `details(array $ids, ?int $maxAgeSeconds = null): array<string, array{workshop_id, title, description, preview_url, time_updated:?int}>`
  - `degraded(): bool`: the last `details()` call answered from stale cache, or partly not at all
  - `clearBackoff(): void`
  - `collectionChildren(string): array`
  - `search(?string, int $page, int $perPage, string $sort, int $days, array $tags): array{total, items}`, which throws when there is no key
  - `SteamManifests`:
    - `static parseBuildId(string $acf): ?int`
    - `static parseWorkshopTimes(string $acf): array<string,int>` (workshopId => timeupdated)
    - `installedBuild(Server): ?int`
    - `workshopTimes(Server): ?array` (null = unreadable)
    - `appId(Server): string` (`SRCDS_APPID` variable, else `'380870'`)

- [ ] **Step 1: Write the failing tests**

```php
assertTrue(SteamWorkshop::parseWorkshopId('2875848298') === '2875848298', 'plain id');
assertTrue(SteamWorkshop::parseWorkshopId('https://steamcommunity.com/sharedfiles/filedetails/?id=2875848298&x=1') === '2875848298', 'url id');
assertTrue(SteamWorkshop::parseWorkshopId('hello') === null, 'garbage');
assertTrue(SteamWorkshop::extractModIds("[b]Mod ID:[/b] Foo\nWorkshop ID: 1\nMod ID: Bar") === ['Foo', 'Bar'], 'mod ids');
assertTrue(SteamManifests::parseBuildId('"AppState" { "buildid" "26486687" }') === 26486687, 'build');
assertTrue(SteamManifests::parseBuildId('nonsense') === null, 'no build');
$acf = '"AppWorkshop" { "WorkshopItemsInstalled" { "2142622992" { "size" "1" "timeupdated" "1785664447" } "2503622437" { "timeupdated" "1797059912" } } "WorkshopItemDetails" { "2142622992" { "timeupdated" "1" } } }';
assertTrue(SteamManifests::parseWorkshopTimes($acf) === ['2142622992' => 1785664447, '2503622437' => 1797059912], 'only the Installed block');
assertTrue(SteamManifests::parseWorkshopTimes('"AppWorkshop" { "WorkshopItemsInstalled" { "1" {') === [], 'unbalanced -> empty');
```

- [ ] **Step 2: Run them to verify they fail**

Run: `docker exec pelican-panel php /tmp/zcm-check/tests/WorkshopParsingTest.php`
Expected: a fatal "Class ... SteamWorkshop not found".

- [ ] **Step 3: Implement both classes**

`parseWorkshopTimes` uses balanced-brace matching from the `{` after `"WorkshopItemsInstalled"`, like
WildBrianNL's `ModScanner::matchBrace`. It returns `[]` when there is no closing brace. Inside the block it
reads each `"<id>" { ... "timeupdated" "<n>" ... }`.

- [ ] **Step 4: Run the tests to verify they pass**

Expected: no FAIL lines, exit code 0.

- [ ] **Step 5: Commit** (`git add src/Workshop src/Updates/SteamManifests.php tests/WorkshopParsingTest.php`)

### Task 2: Mod list and world guard

**Files:**
- Create: `src/Workshop/ModList.php`: Tevo's `ModListService`, using `ServerFiles` and `SaveRepository`
  with an explicit `$save`.
- Create: `src/Workshop/WorldMods.php`: Tevo's `WorldModsService`. The world folder is
  `besideConfigDir(configDir, 'Saves/Multiplayer/<save>')`, and the cache key includes the save.
- Test: `tests/container/ModListTest.php`. It boots the app, binds a `ServerFiles` subclass with an
  in-memory filesystem, and uses `Server::find(24)` only as a model, with no Wings calls.

**Interfaces:**
- Consumes: `SaveRepository::readIniRaw(Server, string $save): string`,
  `SaveRepository::setIniKeys(Server, string $save, array $values): void`,
  `ServerFiles::read/write/list/delete`, `ServerFiles::configDir(Server)`.
- Produces:
  - `ModList::FILE = '.zomboid-workshop.json'`
  - `load(Server): array{mods, extra_mod_ids, homologation, last_apply}`
  - `save(Server, array): void`
  - `static plan(array $data): array{workshop_ids, mod_ids}`
  - `readIni(Server, string $save): array{workshop_ids, mod_ids}` (throws `RuntimeException` on an empty ini)
  - `applyToIni(Server, string $save, array $data): array{workshop_ids, mod_ids}`
  - `canUndoApply(Server, array $data): bool`
  - `undoApply(Server, string $save, array $data): array`
  - `scanModIdsOnDisk(Server, string $workshopId): array`
  - `static mergeFromIni(array $data, array $ini, array $details, array $diskIds): array{data, imported, extras, disabled}`
    (the pure part of Tevo's `importFromIni`)
  - `static entryModIds(array $entry): array`
  - `bootMarker(Server): ?string`
  - `WorldMods`:
    - `worldModIds(Server, string $save): ?array`
    - `victims(Server, string $save, array $data): ?array`
    - `entryModsInWorld(Server, string $save, array $entry): ?array`

- [ ] **Step 1: Write the failing tests**

```php
// plan: candidates and disabled entries skipped, order kept, extra ids appended, unique
$data = ['mods' => [
    ['workshop_id' => '1', 'mod_ids' => ['A', 'B'], 'selected_mod_ids' => ['A'], 'enabled' => true],
    ['workshop_id' => '2', 'mod_ids' => ['C'], 'enabled' => false],
    ['workshop_id' => '3', 'mod_ids' => ['D'], 'enabled' => true, 'status' => 'candidate'],
    ['workshop_id' => '4', 'mod_ids' => ['A', 'E'], 'enabled' => true],
], 'extra_mod_ids' => ['X']];
assertTrue(ModList::plan($data) === ['workshop_ids' => ['1', '4'], 'mod_ids' => ['A', 'E', 'X']], 'plan');
// applyToIni writes only Mods=/WorkshopItems= into the chosen save and keeps other keys
$fs->files['.cache/Server/BTBZomb1.ini'] = "PVP=true\nMods=old\nWorkshopItems=9\n";
$fs->files['.cache/Server/btbtest.ini'] = "Mods=keep\n";
app(ModList::class)->applyToIni($server, 'BTBZomb1', $data);
assertTrue(str_contains($fs->files['.cache/Server/BTBZomb1.ini'], "Mods=A;E;X") && str_contains($fs->files['.cache/Server/BTBZomb1.ini'], 'PVP=true'), 'writes chosen save');
assertTrue($fs->files['.cache/Server/btbtest.ini'] === "Mods=keep\n", 'other save untouched');
assertTrue(json_decode($fs->files['.zomboid-workshop.json'], true)['last_apply']['ini']['mod_ids'] === ['old'], 'undo snapshot');
// empty ini refuses (Review Focus 1)
$fs->files['.cache/Server/Empty.ini'] = '';
try { app(ModList::class)->applyToIni($server, 'Empty', $data); assertTrue(false, 'empty ini must throw'); } catch (RuntimeException) {}
assertTrue($fs->files['.cache/Server/Empty.ini'] === '', 'nothing written');
// mergeFromIni: ini items become active and in ini order, unknown list items get disabled, unclaimed ids kept as extras
$r = ModList::mergeFromIni(['mods' => [['workshop_id' => '7', 'mod_ids' => ['Z'], 'enabled' => true]], 'extra_mod_ids' => []],
    ['workshop_ids' => ['5'], 'mod_ids' => ['M', 'Lone']], ['5' => ['title' => 'Five', 'description' => 'Mod ID: M']], ['5' => []]);
assertTrue($r['data']['mods'][0]['workshop_id'] === '5' && $r['data']['mods'][0]['selected_mod_ids'] === ['M'], 'imported');
assertTrue($r['data']['mods'][1]['enabled'] === false && $r['disabled'] === 1, 'disabled leftover');
assertTrue($r['extras'] === ['Lone'], 'extras');
```

- [ ] **Step 2: Run them to verify they fail**

Run: `docker exec pelican-panel php /tmp/zcm-check/tests/container/ModListTest.php`. Expected: class not found.

- [ ] **Step 3: Implement `ModList` and `WorldMods`**

- `applyToIni` reads `readIniRaw` and throws `RuntimeException('The server config for <save> could not be read; nothing was written.')`
  when the result is `''`.
- It writes through `setIniKeys($server, $save, ['WorkshopItems' => implode(';', …), 'Mods' => implode(';', …)])`.
- It stores `last_apply = ['boot' => bootMarker(), 'save' => $save, 'ini' => <before>]`.
- The boot marker reads `<besideConfigDir(configDir,'Logs')>`.

- [ ] **Step 4: Run the tests to verify they pass.**
- [ ] **Step 5: Commit.**

### Task 3: Update detection, state, notifications and the restart flow

**Files:**
- Create: `src/Updates/GameBuild.php`: `latest(string $appId, bool $fresh = false): ?int` from
  `https://api.steamcmd.net/v1/info/<appId>`, path `data.<appId>.depots.branches.public.buildid`. Cached
  10 min; failures are not cached.
- Create: `src/Updates/UpdateChecker.php`
- Create: `src/Updates/UpdateState.php`
- Create: `src/Updates/Notifier.php`
- Create: `src/Updates/ServerConsole.php`, an interface, plus `src/Updates/PelicanConsole.php`, the real
  implementation.
- Create: `src/Updates/RestartFlow.php`
- Test: `tests/UpdateRulesTest.php` (standalone, pure functions) and `tests/container/RestartFlowTest.php`
  (booted, with fakes).

**Interfaces:**
- Consumes: Task 1 `SteamManifests`, `SteamWorkshop::details/degraded`, Task 2 `ModList::readIni`,
  `SaveRepository::eggSaveName`.
- Produces:
  - `UpdateChecker::outdatedItems(array $enabledIds, array $acfTimes, array $steamTimes, int $skew = 300): array{outdated: list<string>, missing: list<string>}`.
    It's static and pure. Items without an acf entry go to `missing`. Items without a steam time are skipped.
  - `UpdateChecker::check(Server, bool $fresh = false): array{game: array{outdated:bool, installed:?int, latest:?int}, mods: list<array{id, title, acf, steam}>, missing: list<string>, degraded: bool, note: string}`.
    Mods come from the booted save `eggSaveName`. `degraded` is set when any source was unknown.
  - `UpdateState`:
    - `read(Server): array{settings: array{game_auto:bool, warn_minutes:int, check_minutes:int}, run: array, notified: ?string, last_check: ?array}`
      (values clamped to the Global Constraints ranges)
    - `write(Server, array): void`
    - `const DEFAULTS`
  - `Notifier`:
    - `static fingerprint(list<array{id, steam}>): ?string` (sorted `id:steam` joined by `,`; empty → null)
    - `recipients(Server): Collection<User>`
    - `send(Server, string $title, string $body, string $status = 'info'): void` (Filament
      `Notification::make()->...->sendToDatabase($users)`)
  - `ServerConsole`:
    - `send(Server, string $command): void`
    - `restart(Server): void`
    - `players(Server): ?int`
    - `isRunning(Server): bool`
  - `RestartFlow`:
    - `__construct(UpdateState, UpdateChecker, ServerConsole, Notifier, ?\Closure $now = null)`
    - `tick(Server): void`
    - `updateModsNow(Server, string $by): string`: returns a user message. Throws `RuntimeException` when
      `AUTO_UPDATE` != 1 or a run is active.
    - `static autoUpdateVariableOk(Server): bool`

- [ ] **Step 1: Write the failing tests**

```php
// pure rules (tests/UpdateRulesTest.php)
$r = UpdateChecker::outdatedItems(['1', '2', '3', '4'], ['1' => 1000, '2' => 1000, '4' => 1000], ['1' => 1301, '2' => 1300, '3' => 9999]);
assertTrue($r['outdated'] === ['1'] && $r['missing'] === ['3'], 'skew 300, missing, no steam time skipped');
assertTrue(Notifier::fingerprint([['id' => '2', 'steam' => 5], ['id' => '1', 'steam' => 9]]) === '1:9,2:5', 'fingerprint sorted');
assertTrue(Notifier::fingerprint([]) === null, 'empty fingerprint');
```

`tests/container/RestartFlowTest.php`: a fake clock `$t`, a `FakeConsole` (records commands and restarts,
with settable players/running), a `FakeChecker` (settable result), a `FakeNotifier` (records messages),
and `UpdateState` pointed at a temp dir. Scenarios, each one an `assertTrue`:

1. Game outdated, `game_auto` on, 3 players → phase `warning`, and the command list contains
   `servermsg "Server restarting in 5 minutes for a game update"`. After +4 min: one `"in 1 minute"`.
   After +5 min: 10 countdown messages, a `save`, one restart, phase `verifying`.
2. Same, but 0 players → a restart on the first tick with no warnings.
3. Verifying, +8 min, running, build changed → phase `idle`, `"Update installed, welcome back"` sent,
   `game_auto` still true.
4. Verifying, +8 min, running, build unchanged → phase `failed`, `game_auto` false, 1 notification. Ticks
   at +9 and +60 min: no further restart (still 1 restart total). *(Review Focus 3)*
5. Verifying, not running at +31 min → `failed`, 1 notification.
6. Checker degraded with the game unknown → no restart, no notification, phase `idle`. *(Review Focus 2)*
7. Mods outdated with the same fingerprint over 5 ticks (each past `check_minutes`) → exactly 1
   notification. A changed steam time → a 2nd notification. *(Review Focus 4)*
8. `game_auto` off with the game outdated → no restart, but the mod notices still run.
9. `updateModsNow` → phase `warning` with reason `mod`. Verify with acf times advanced → idle. With acf
   unchanged → `failed`, notify, `game_auto` unchanged.
10. A second automatic restart within 30 min of the last one → none.

- [ ] **Step 2: Run them to verify they fail.**
- [ ] **Step 3: Implement**

- `RestartFlow::tick` dispatches on `run.phase`: `idle`, `warning`, `verifying` or `failed` (inert).
- In idle it only checks when `now >= run.next_check_at`, then sets `next_check_at = now + check_minutes*60`.
- Mod notices: when the fingerprint is non-null and differs from `state.notified`, call
  `Notifier::send($server, '<n> mod update(s) available on <server name>', <titles, comma separated, max 10>)`
  and store it. When the fingerprint is null, clear `notified`.
- Game restart: only when `game_auto && game.outdated && !degraded-for-game && now >= last_restart_at + 1800 && autoUpdateVariableOk`.
- `warning` stores `restart_at`, `announced`, `reason`, `stale_ids`, `acf_before`, `build_before` and `manual`.
- `PelicanConsole`:
  - `send` uses `$server->send()`
  - `restart` uses `DaemonServerRepository::setServer()->power('restart')`
  - `players` sends `players` and reads `Players connected (N)` from the newest
    `<besideConfigDir(configDir,'Logs')>/*DebugLog-server.txt` after the offset, waiting up to 6 s
  - `isRunning` uses `$server->retrieveStatus()` / the daemon's `state === 'running'`, else false

- [ ] **Step 4: Run both tests to verify they pass.**
- [ ] **Step 5: Commit.**

### Task 4: Scheduler, settings and wiring

**Files:**
- Create: `src/Console/UpdatesTickCommand.php`, signature `zomboid-config-manager:updates-tick {--server=} {--dry-run}`.
  - It iterates over Zomboid servers (`Access::isZomboidServer`) that are not in a conflict state, and
    calls `RestartFlow::tick` in a per-server try/catch with `Log::error`.
  - `--dry-run` binds a recording `ServerConsole` and prints what it would do. The state is written to a
    temp dir, not the real one.
- Modify: `src/Providers/ZomboidConfigRouteServiceProvider.php`:
  - register the command (console only)
  - schedule `zomboid-config-manager:updates-tick` `everyMinute()->withoutOverlapping()` inside `app->booted`
  - bind `ServerConsole` → `PelicanConsole`
  - load translations from `lang/` under namespace `zomboid-config-manager`
- Modify: `src/ZomboidConfigManagerPlugin.php`:
  - implement `App\Contracts\Plugins\HasPluginSettings` with `use App\Traits\EnvironmentWriterTrait`
  - `getSettingsForm()`: a `TextInput` `steam_api_key`, password, revealable, with helper text
    "Only needed for searching the Workshop inside the panel."
  - `getSettingsFormData(): ['steam_api_key' => '']` (never echo the key)
  - `saveSettings`: writes `ZCM_STEAM_API_KEY` only when filled
  - `VERSION = '3.2.0'`
- Modify: `config/zomboid-config-manager.php`, adding `'steam_api_key' => env('ZCM_STEAM_API_KEY')`.
- Create: `lang/en/workshop.php` (Tevo's English strings, with `search_needs_key` changed to point at
  Admin → Plugins → Project Zomboid Server Settings).
- Test: none of its own. This is verified by the Task 6 container checks: `php artisan list` shows the
  command, `schedule:list` shows it, the dry run prints.

- [ ] **Step 1: Implement the files above.**
- [ ] **Step 2: Copy to `/tmp/zcm-check` and run the class-load check.** Expected: "N files, 0 problems".
- [ ] **Step 3: Commit.**

### Task 5: Mods page, widgets and navigation

**Files:**
- Create: `src/Filament/Server/Pages/PzModsPage.php`
  - It uses `InteractsWithZomboidServer` and `HasTabs`, but not `BlockAccessInConflict`.
  - `mount()`: `resolveSave()` and `loadDefaultActiveTab()`.
  - Header actions: `switchSaveAction()`. When `$save !== $eggSave`, a warning banner reads "You are
    editing <save>, but the server boots <eggSave>."
  - Tabs: `find`, `test`, `server` (with the update badge count), `updates`.
  - Footer widgets get `['save' => $this->save]` through `getWidgetData()`.
  - The `updates` tab is a schema section with:
    - toggles and selects bound to `UpdateState` settings (saved via a Save action that needs `canWrite()`)
    - a status line from `last_check`
    - a "Check now" action (`UpdateChecker::check($server, true)`, shows the result, never restarts)
    - a "Turn on AUTO_UPDATE" action, visible when `!autoUpdateVariableOk`, owner or root admin only
    - the current run phase and note
- Create: `src/Filament/Server/Widgets/ModsTableBase.php` (Tevo's `BaseModsTable`)
  - `#[Locked] public string $save = ''`
  - every write action has `->visible(fn () => $this->canWrite())`, plus `abort_unless($this->canWrite(), 403)`
    inside each action
  - `deleteModFiles` needs `file.delete`
  - the test server must pass `Access::allows($hml, user, ['file.create','file.update'])`
- Create: `src/Filament/Server/Widgets/FindModsTable.php`, `TestModsTable.php`, `ServerModsTable.php`
  - ports of Tevo's three tables, with strings from `trans('zomboid-config-manager::workshop.*')`
  - `ServerModsTable` adds:
    - an "Update available" badge column (outdated ids from `UpdateState.last_check`)
    - an "Update mods now" header action: needs `control.restart`, confirms with the warning time, calls
      `RestartFlow::updateModsNow`
    - its restart action needs `control.restart`
  - `importFromIni` calls `ModList::mergeFromIni`
  - On the first render, when `.zomboid-workshop.json` is missing and the ini has `WorkshopItems`, it
    auto-imports once, writing only the JSON.
- Modify: `src/ZomboidConfigManagerPlugin.php`, registering `PzModsPage` and
  `$panel->widgets([FindModsTable::class, TestModsTable::class, ServerModsTable::class])`.
- Modify: navigationSort in `PzServerSettingsPage` 51→52, `PzSandboxPage` 52→53, `PzSpawnsPage` 53→54.
- Modify: `InteractsWithZomboidServer::manageModsUrl()` returns `PzModsPage::getUrl()`. The overview text
  becomes "Workshop items, load order and updates."
- Test: `tests/container/RenderModsTest.php`. As a root admin, mount `PzModsPage` and each widget for
  server 24 with ServerFiles writes and the console stubbed: every render is OK, and the stub recorded
  0 writes, except the first-visit JSON import, which goes to the stub. As a fake subuser with only
  `file.read-content` (an in-memory `Subuser` relation): it renders, `canWrite()` is false, and calling the
  `apply` action is refused. *(Review Focus 5)* It also checks that the Console/dashboard page doesn't
  list the new widgets.

- [ ] **Step 1: Write the render test.**
- [ ] **Step 2: Run it to verify it fails** (`PzModsPage` not found).
- [ ] **Step 3: Implement the page, the widgets and the registration.**
- [ ] **Step 4: Run the render test, the class-load check and all earlier tests.** Expected: all OK.
- [ ] **Step 5: Commit.**

### Task 6: Credits, docs and the full verification

**Files:**
- Create: `LICENSE`, containing this plugin's MIT notice (Trollmeneerr) and the full MIT notices of
  "Tevo (Estevão Campos Andrade)" and "WildBrianNL", each with a line naming what came from them.
- Modify: `README.md`:
  - "What you can do" gets mods and updates bullets
  - a new "Mods and updates" section, written for end users
  - the settings table gets `ZCM_STEAM_API_KEY`
  - a "Credits" section
- Modify: `plugin.json` (version 3.2.0, description mentions mods).
- Create: `.gitattributes` with `docs/ export-ignore` and `tests/ export-ignore`.

- [ ] **Step 1: Write the files.**
- [ ] **Step 2: Full container verification on a copy:** php -l on everything, the class-load check, all
  four test scripts, `RenderModsTest`, and
  `php artisan zomboid-config-manager:updates-tick --server=24 --dry-run` run against the copy. Expected:
  all pass, and the dry run prints the detected game build or mods with "would …" lines and sends nothing.
- [ ] **Step 3: Commit.**

### Task 7: Deploy and remove the separate plugin

- [ ] **Step 1:** Copy the live `plugins/zomboid-config-manager` and `plugins/zomboid-workshop` folders to
  `/root/plugin-backups/2026-12-12-pre-mods/`.
- [ ] **Step 2:** Build the new tree from `git archive HEAD` (minus docs/tests via `.gitattributes`), keep
  the live `meta` block, `chown -R 82:82`, then `cp -a` over the live folder and remove files that are no
  longer present.
- [ ] **Step 3:** Uninstall the old plugin: `php artisan p:plugin:uninstall zomboid-workshop` (or delete
  its folder if uninstall refuses a crashed plugin), then `rm -rf plugins/zomboid-workshop`,
  `optimize:clear` and `queue:restart`.
- [ ] **Step 4:** Verify:
  - `p:plugin:list` shows Project Zomboid Server Settings 3.2.0 enabled and no Zomboid Workshop Mods
  - `schedule:list` contains the tick
  - the live render of all five Zomboid pages works, with the console stubbed
  - one real `updates-tick` run logs no errors (game_auto is off, so it can only notify)
  - laravel.log has no new errors
- [ ] **Step 5:** Merge `workshop-mods` into `main` locally. Don't push or release until the owner has tested.
