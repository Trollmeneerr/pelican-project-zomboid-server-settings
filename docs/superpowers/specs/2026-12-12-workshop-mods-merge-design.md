# Workshop mods page and update handling: design

Date: 2026-12-12. Plugin: Project Zomboid Server Settings (`zomboid-config-manager`), target version 3.2.0.

## Intent

The owner wants one Zomboid plugin that does everything. The goal is that players never get locked out by
outdated mods or an outdated game, and that nobody has to hand-edit `Mods=` / `WorkshopItems=`.

They installed **Zomboid Workshop Mods** (Tevo, MIT, v0.9.0). It crashes on the current Pelican, and they
want it merged into this plugin as the second sidebar entry, with the separate plugin removed afterwards.
They also want update handling on the Mods page:

- **Game updates:** automatic. Players get a 5-minute warning, then the server restarts and installs the update.
- **Mod updates:** only when the owner says so. Show a panel notification when updates exist, then wait for
  them to press a button.
- **Notifications go to:** root admins and the server's owner, nobody else.

## Goals

1. A **Zomboid Mods** page in this plugin, second in the Zomboid sidebar group (right after "Zomboid").
   It has all of Tevo's features:
   - search the Workshop (needs a Steam Web API key)
   - add a mod by URL or ID, and import a whole collection (no key needed)
   - turn mods on and off, change the load order, edit the mod IDs of an item, rescan, remove (with or
     without deleting the files)
   - **Save to server**, with the world guard that warns before removing mods the current world contains
   - undo the last save until the next boot
   - import the current list from the ini
   - the optional test-server ("staging") flow: candidates, approve, reject, start the test server,
     push the candidates to it
   - restart the server
2. It works on the current Pelican: Laravel 13, Filament 5 schemas, and the `HasPluginSettings` contract
   with `getSettingsFormData`.
3. It always edits the world the server really boots. The ini comes from this plugin's save resolution
   (`SaveRepository`/`ServerFiles::configDir`), never "the shortest .ini name". On BTBZomboid that is
   `BTBZomb1.ini`, not `btbtest.ini`.
4. Permissions use this plugin's `Access::allows` rules:
   - view the page: `file.read-content`
   - change mods: `file.create` + `file.update`
   - delete mod files: `file.delete` as well
   - restart, and "Update mods now": `control.restart`
   - test server: write permissions on that server as well
5. **Game auto-update.** A per-server switch, off by default. While on, the plugin checks Steam every few
   minutes. When the installed build is older than the public build it:
   - warns in game 5 minutes ahead (the time is a setting), again 1 minute ahead, then counts down 10 seconds
   - sends `save`, then restarts through Pelican's power action
   - after the restart, checks that the build changed. If it didn't, it switches itself off and notifies
     instead of restarting again
   - skips the warnings when nobody is online
   - refuses to switch on when the egg's `AUTO_UPDATE` variable is not `1`, and offers to set it
6. **Mod update notices.** Workshop items in the active `WorkshopItems=` whose Steam `time_updated` is
   newer than SteamCMD's recorded `timeupdated` count as outdated. They get:
   - an "update available" badge in the list
   - one panel (database) notification per new set of updates, sent to root admins and the server owner
7. **Update mods now** button: the same warning, countdown and restart flow, with reason "mod". It
   verifies that the items' `timeupdated` moved, and notifies on failure. It never repeats on its own.
8. The overview's "Manage mods" link points at the new page.
9. The MIT notices of Tevo and WildBrianNL are kept in a `LICENSE`/credits file and in the README.
10. After deployment, the separate `zomboid-workshop` plugin is uninstalled and its folder removed.

## Non-goals

- Automatic mod updates. Mods update only when the owner presses the button.
- Backups before restarts. The owner didn't ask for them, and they have the Automatic Backups plugin.
- Translations. The page is English, like the rest of the plugin. Tevo's 7 language files are dropped.
- Migrating WildBrianNL's `.pz-mod-manager.json` side-car. It is left untouched on the server.
- An update history list, or changelog viewers.

## Anti-goals (failure even if it "works")

- Restarting a live server on uncertain information. A failed Steam lookup, an unreadable manifest or an
  unknown build must mean "no update", never "update".
- Restarting more than once for the same update. No restart loops.
- Writing mods into a world the server doesn't boot.
- Notification spam: a new notice every tick for the same updates.
- Subusers without the permission being able to change mods or restart.
- Breaking the existing Server Settings, Sandbox, Spawns or Overview pages, or their sidebar labels.

## Constraints

- **The plugins folder is live.** Develop in `/root/plugin-repos/pelican-project-zomboid-server-settings`.
  Class-check in the container with a loader prepended after the vendor autoload. Swap files in with
  `cp -a` (the host has no rsync), keep the live `meta` block, then run `optimize:clear` and `queue:restart`.
- **Never test saves or restarts on the live servers.** Use stubbed file and power services that record
  calls. BTBZomboid (#24) is the only PZ server.
- Steam endpoints:
  - `GetPublishedFileDetails` and `GetCollectionDetails`: keyless, IP rate-limited. Batch 50 ids per call
    and cache.
  - `QueryFiles` (search): needs the key.
  - Public game build: the community mirror `api.steamcmd.net`. Any failure means unknown.
- Files on the server:
  - `steamapps/appmanifest_<SRCDS_APPID or 380870>.acf`, field `buildid`
  - `steamapps/workshop/appworkshop_108600.acf`, block `WorkshopItemsInstalled`, per item `timeupdated`
  - Both exist on BTBZomboid.
- Console commands go out with `$server->send()`. `servermsg "<text>"` is the only broadcast. Players are
  counted by sending `players`, then reading `Players connected (N)` from the newest `DebugLog-server.txt`
  in `<cachedir>/Logs`.
- Filament 5 notes:
  - Toggles cast with `boolval`, so convert ini strings before `fill()`.
  - Avoid trait collisions with Pelican traits (`HasTabs::$activeTab`, `BlockAccessInConflict::canAccess`).
- **Keep Tevo's per-server list file name** `.zomboid-workshop.json`, so anyone who used Tevo's plugin
  keeps their list. On BTBZomboid it doesn't exist yet. The first visit builds the list from the active ini.

## Approaches

- **A. Port Tevo's page and adapt WildBrianNL's update checker.** *Chosen by the owner.* Tevo's code is
  rebuilt inside this plugin's namespace on top of `ServerFiles`/`SaveRepository`/`Access`. The update
  checker reuses WildBrianNL's tested ideas:
  - reading the game build from the acf, and the public build from api.steamcmd.net
  - batched, cached Steam details with a backoff
  - counting players via the log
  - the warning → countdown → restart → verify-or-stop state machine

  It is cut down to the owner's rules. This takes careful adaptation, but it is the safest base for the
  part that restarts a live server.
- **B. The same page, with the update checker written from scratch.** Smaller, but the risky "is an
  update really there" logic would start untested. Rejected.
- **Not considered further:** keeping Tevo's plugin separate (the owner wants one plugin), and starting
  from WildBrianNL's Mods page (the owner chose Tevo's features).

## Design

### Placement

- `PzModsPage`: slug `zomboid-mods`, label "Zomboid Mods", icon `tabler-packages`, navigationSort 51.
  The existing pages move to Settings 52, Sandbox 53, Spawns 54, so the order is Zomboid, Zomboid Mods,
  Zomboid Settings, Zomboid Sandbox, Zomboid Spawns.
- Page access: the existing `InteractsWithZomboidServer::canAccess` (Zomboid server, not in a conflict
  state, `file.read-content`).
- The page's tabs:
  1. **Find mods** (search, add by URL, import collection)
  2. **Test** (staging)
  3. **On the server** (the list, save, undo, import from ini, restart, update badges, Update mods now)
  4. **Updates** (game auto-update settings and status, Check now)
- Each table tab is a Filament table widget, as in Tevo's plugin. Widgets are registered with the panel
  and resolve the tenant server themselves.

### Code layout (namespace `ZomboidConfigManager`)

- `Workshop/SteamWorkshop.php`: details (batched 50, cached, 10-minute backoff, deleted items remembered),
  collection children, search (key), parse IDs/URLs, extract mod IDs from descriptions.
- `Workshop/ModList.php`: loads and saves `.zomboid-workshop.json`. Covers plan, apply to ini, undo
  window (boot marker from `<cachedir>/Logs`), scan `mod.info` IDs on disk, and import from ini. The ini
  path comes from `SaveRepository` for the save being edited.
- `Workshop/WorldMods.php`: reads `<cachedir>/Saves/Multiplayer/<save>/WorldDictionaryReadable.lua`.
  An unknown result is a first-class state.
- `Updates/SteamManifests.php`: installed game build, and per-item `timeupdated` from the workshop acf.
- `Updates/GameBuild.php`: public build from api.steamcmd.net, cached 10 minutes, failures not cached.
- `Updates/UpdateChecker.php`: answers "is the game outdated? which enabled items are outdated?" with
  three outcomes: found / nothing / could not check.
- `Updates/UpdateState.php`: per-server settings and run state, kept as JSON at
  `storage/app/zomboid-config-manager/updates/server-<id>.json`. Settings and the state machine live on
  the panel, not in the server volume.
- `Updates/RestartFlow.php`: the state machine.
  - `idle → warning → verifying → idle`, or `→ failed`
  - Reasons: `game`, `mod`, `mod and game`.
  - One minute tick. The countdown runs in-process (≤ 10 s).
  - Power goes through Pelican's `DaemonServerRepository`.
- `Updates/Notifier.php`: Filament database notifications to root admins and the owner, deduplicated by a
  fingerprint of `id:steam_time` pairs stored in the state.
- `Console/UpdatesTickCommand.php` (`zomboid-config-manager:updates-tick`): scheduled every minute with
  `withoutOverlapping`, registered in the existing service provider.
- `Filament/Server/Pages/PzModsPage.php` and `Filament/Server/Widgets/{FindMods,TestMods,ServerMods}Table.php`
  plus a shared base. The Updates tab is a form section on the page.
- `ZomboidConfigManagerPlugin` implements `HasPluginSettings`. The one setting is the Steam Web API key,
  written to `.env` as `ZCM_STEAM_API_KEY` and read through `config('zomboid-config-manager.steam_api_key')`.
  `getSettingsFormData` returns the current values, with the key masked as "set / not set".

### Update rules

- **Detection:**
  - Game: outdated only when both builds are known and public > installed.
  - Mods: compare the active ini's `WorkshopItems=` ids that have an acf entry. An item is outdated when
    Steam `time_updated` > acf `timeupdated` + 300 s of allowed clock skew. Items with no acf entry yet
    are "not downloaded yet", not outdated.
- **Game auto-update** (when switched on):
  - The tick checks every `check_minutes` (default 5, range 1–60).
  - On a game update the server enters `warning`:
    - Players are counted. With 0 players, the restart happens right away.
    - Otherwise players get `servermsg` warnings at `warn_minutes` (default 5, range 1–30) and at 1 minute,
      then a 10-second countdown.
    - Then `save`, then restart.
  - Pending mod updates ride along with that restart, which installs them too. The notice says so.
  - **Verify:** wait at least 8 minutes, at most 30, for the server to be running again. Then:
    - If the build is unchanged, or still outdated for the build it restarted for, enter `failed`: the
      switch turns off and a notification explains why.
    - If the server doesn't come back in 30 minutes, the same.
    - On success, back to idle, plus a short "update installed" `servermsg`.
- **Mod notices:** the tick runs the mod comparison every `check_minutes` for every PZ server, even with
  game auto-update off, because the owner wants the notifications regardless. A new fingerprint sends one
  notification. A fingerprint that empties out (updated) resets it.
- **Update mods now:** sets the run to `warning` with reason `mod` (or `mod and game`) and a warning of
  `warn_minutes` (0 if nobody is online), then follows the same flow. Verify checks that each outdated
  item's acf `timeupdated` advanced. On failure it notifies, without switching anything off.
- **AUTO_UPDATE:** game auto-update and Update mods now refuse to run unless the egg variable
  `AUTO_UPDATE` is `1`. A button sets it (needs `startup.update`, or owner/admin).
- **Safety:**
  - Every restart is recorded with a timestamp, and a minimum of 30 minutes passes between automatic
    restarts.
  - Any exception inside the tick is logged per server and never restarts anything.

### What's left to the builder

- Exact table columns and labels, as long as Tevo's features and the badges are present.
- How to split widgets versus page sections, within the Filament 5 constraints.
- Wording of the in-game messages. Defaults:
  - "Server restarting in :minutes minutes for a game update"
  - "Server restarting in 1 minute"
  - "Restarting in :seconds"
  - "Update installed, welcome back"

## Testing

- **Standalone unit tests** (`tests/`): acf parsing, outdated detection with the skew, the ini line
  replacement, plan/apply, the state machine with fake clock/power/console/players (game update, nobody
  online, verify success, verify failure, no loop), and notification dedupe.
- **In the container:** a class-load check of every class from the repo copy. Render each page and tab for
  BTBZomboid as a root admin, with writes and power captured by stubs and nothing sent.
- **A dry-run tick for BTBZomboid** with power and console stubbed: report what it would do.
- **After deploying:** `p:plugin:list` shows the plugin enabled, logs are clean, and the scheduler tick runs.
  Game auto-update stays **off** until the owner switches it on.
