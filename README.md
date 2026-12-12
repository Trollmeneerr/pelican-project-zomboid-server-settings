# Project Zomboid Server Settings

A Pelican plugin for **Project Zomboid (Build 42)** servers that lets you change your world settings from the panel. You don't need to edit config files.

## What you can do

- **Manage your worlds**: create, copy, delete and switch between world saves.
- **Change server settings** such as the name, password, player limit and PvP. Use simple mode for the common settings or expert mode to see every setting.
- **Customise sandbox rules** such as zombie count, loot, time and mod options. You can also set a starter kit that new players spawn with.
- **Choose where players spawn**: pick towns, or drop your own spawn points on a built-in map.
- **Use presets** to apply a ready-made setup in one click, or copy settings from another of your Zomboid servers.
- **Save and restart** in one click.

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

## Settings for your setup

Everything works without changes on the common Project Zomboid eggs. If your egg is set up differently, add these lines to the panel's `.env` file, then restart the panel.

| Setting | What it does | Default |
|---|---|---|
| `ZCM_SERVER_NAME_VARIABLE` | The startup variable that holds your world (save) name. | `SERVER_NAME` |
| `ZCM_CONFIG_DIRS` | Where to look for the server's settings folder, in order (comma-separated). | `.cache/Server,Zomboid/Server` |
| `ZCM_MAP_TILES` | Where the map pictures are loaded from. Change this when a new map version is published. | projectzomboidmap.com |

## Who can use it

Server owners and admins can use everything. Subusers need the **read files** permission to see the pages, **create** and **update files** to save changes, **delete files** to delete saves and presets, and **restart** to restart the server.

Saved server-setting presets and the spawn library are private to each user.
