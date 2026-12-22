# Project Zomboid Server Settings

A Pelican plugin for **Project Zomboid (Build 42)** servers that lets you change your world settings from the panel. You don't need to edit config files.

## What you can do

- **Manage your worlds**: create, copy, delete and switch between world saves.
- **Manage Workshop mods**: search the Workshop, add mods by link or a whole collection, try new mods on a test server first, and set the load order.
- **Stay up to date**: get a panel notification when mods have updates, update them with one button, and let game updates install themselves with a warning to players.
- **Change server settings** such as the name, password, player limit and PvP. Use simple mode for the common settings or expert mode to see every setting.
- **Customise sandbox rules** such as zombie count, loot, time and mod options. You can also set a starter kit that new players spawn with.
- **Choose where players spawn**: pick towns, or drop your own spawn points on a built-in map.
- **Use presets** to apply a ready-made setup in one click, or copy settings from another of your Zomboid servers.
- **Save and restart** in one click.
- **Keep working while a server is offline**: view and change settings, and have them sent once it is back.

## Install

You need admin access to your Pelican panel.

### Option 1: Install from a link (easiest)

1. In Pelican, open **Admin → Plugins**.
2. Click **Import from URL** and paste this link:
   ```
   https://github.com/Trollmeneerr/pelican-project-zomboid-server-settings/archive/refs/heads/main.zip
   ```
3. Find the plugin in the list, click **Install**, then **Enable**.

### Option 2: Install from a zip file

1. [**Download the latest release**](https://github.com/Trollmeneerr/pelican-project-zomboid-server-settings/releases/latest) and pick the `zomboid-config-manager-v….zip` file under **Assets**.
2. In Pelican, open **Admin → Plugins** and click **Import from File**.
3. Pick the zip you downloaded (no need to unzip it).
4. Find the plugin in the list, click **Install**, then **Enable**.

### Updating

Use the same steps with the newest version. Your settings are kept.

## Mods and updates

Open **Zomboid Mods**, the second item under Zomboid in the server's menu. The first time you open it, your current mods are imported from the world's config. Nothing on the server changes.

- **1 · Find mods**: search the Workshop, or add a mod by its link or ID, or import a whole collection. New mods go to the test queue first.
- **2 · Test & deploy**: optionally pick a second Zomboid server as a test server and try the queued mods there. Approve a mod to move it to the server's list.
- **3 · Deployed mods**: the list your server loads, in load order. Move mods up or down, switch them off or remove them, then press **Save to server**. You can undo a save until the server restarts. Mods the world already uses are marked: taking those out breaks the save for every player, so the page asks first.
- **Updates**: game and mod updates are checked every few minutes.
  - **Mods** are only updated when you say so. When there are updates, the server's owner and the panel's root admins get a notification, and the mods show an **Update available** badge. Press **Update mods now**: players get a warning in game, then the server saves and restarts and downloads the new versions.
  - **Game updates** can install themselves. Switch it on under **Updates → Update settings**. Players get a warning (5 minutes by default), a countdown, then the server saves and restarts. If the update did not install, it stops, switches itself off and notifies you instead of trying again.
  - Updates need the server's **AUTO_UPDATE** startup variable set to 1. The Updates tab tells you when it is off and lets the owner turn it on.

This replaces the separate "Zomboid Workshop Mods" plugin. It uses the same mod list file, so remove that plugin after installing this version.

## When a server is offline

Switch on **Keep a copy for when servers are offline** in **Admin → Plugins → Project Zomboid Server Settings → Settings**. It covers every Project Zomboid server on the panel.

- The panel keeps a copy of the settings files, refreshed every 15 minutes and whenever you open or save a page. A server must have been online once before there is a copy. Copies are encrypted.
- While a server's machine is offline, the pages open from that copy and tell you how old it is.
- **Save and sync later** keeps your changes until the server is back, then sends them by themselves (checked every minute). You can view or cancel what is waiting.
- Only the settings you changed are sent. If the same setting was also changed on the server, nothing is overwritten and you choose which one to keep.
- The server's own file is copied to `zomboid-config-backups/` first. The game is never restarted for you: restart it to apply the changes.
- Installing or deleting mods, creating or deleting saves, editing raw files and restarting need the server to be online.

## Settings for your setup

Everything works without changes on the common Project Zomboid eggs. If your egg is set up differently, add these lines to the panel's `.env` file, then restart the panel.

| Setting | What it does | Default |
|---|---|---|
| `ZCM_SERVER_NAME_VARIABLE` | The startup variable that holds your world (save) name. | `SERVER_NAME` |
| `ZCM_CONFIG_DIRS` | Where to look for the server's settings folder, in order (comma-separated). | `.cache/Server,Zomboid/Server` |
| `ZCM_MAP_TILES` | Where the map pictures are loaded from. Change this when a new map version is published. | projectzomboidmap.com |
| `ZCM_OFFLINE_COPY` | Keep copies for offline servers (`true` or `false`). Same as the switch in the plugin's settings. | `false` |
| `ZCM_STEAM_API_KEY` | Steam Web API key, only needed to search the Workshop inside the panel. You can also set it in **Admin → Plugins → Project Zomboid Server Settings**. Adding mods by link and importing collections work without it. | none |

## Who can use it

Server owners and admins can use everything. Subusers need the **read files** permission to see the pages, **create** and **update files** to save changes (including the mod list and update settings), **delete files** to delete saves, presets and downloaded mod files, and **restart** to restart the server or press **Update mods now**. Root admins can turn on AUTO_UPDATE from the Mods page; the owner can too when the egg lets users edit that variable.

Saved server-setting presets and the spawn library are private to each user.

## Credits

- The Zomboid Mods page is adapted from [Zomboid Workshop Mods](https://github.com/manthrastudios/zomboid-workshop) by Tevo (MIT).
- Update detection adapts ideas from [Project Zomboid Mod Manager](https://github.com/WildBrianNL/pz-mod-manager) by WildBrianNL (MIT).

See [LICENSE](LICENSE) for the full notices.
