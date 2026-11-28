# Zomboid Config Manager (Build 42) — v2.2.9

Pelican-native server plugin for managing **Project Zomboid Build 42** world saves in `.cache/Server/`.

## Highlights
- **Clipboard Link-to-Coords Interceptor (`v2.2.9`)**: Copying a map URL or clicking `projectzomboidmap.com`'s coordinate panel intercepts `navigator.clipboard.writeText` and `document.execCommand('copy')`, converts the link (`#XxYxZoomxZ` or `?XxY`) to `"X, Y"` in the clipboard, and locks the coordinates directly into the popup.
- **Coordinate Locking & Typing-Safe Inputs (`v2.2.7`)**: Hovering the proxied map shows live coordinates; pressing `C` or middle-clicking locks coordinates into the popup without touching your clipboard or triggering live-typing Livewire round-trips (`wire:model` deferred inputs + `int|string` typing tolerance).
- **Custom Spawn Regions & Pin Editing**: Create and edit `serverfile` custom spawn regions (`.cache/Server/*.lua`) and `file` map regions (`media/maps/.../spawnpoints.lua`), edit existing custom pins with `-- @pin` display labels, and manage multi-file spawnpoints cleanly across Easy & Expert modes.
- **SPA-Safe Script Loading & Zomboid-Only Tab**: Loads `/zomboid-config/picker.js?v=2.2.9` cleanly across Filament `wire:navigate` transitions with `0..24000` Build 42 coordinate clamping and Zomboid-only server sidebar filtering.
