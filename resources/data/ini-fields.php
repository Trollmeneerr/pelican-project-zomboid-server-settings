<?php

// Field layout for the Server Settings page (<save>.ini).
// Each field: [key, label, type, extra]. Types: text, password, number, bool, select (extra = options), textarea.
// "easy" is the short list shown in Easy mode; the tab groups are shown in Expert mode.

$bool = 'bool';
$acOptions = ['1' => 'Kick and ban', '2' => 'Kick', '3' => 'Log only', '4' => 'Disabled'];

return [
    'easy' => [
        'Server' => [
            ['PublicName', 'Server name', 'text'],
            ['Password', 'Join password', 'password'],
            ['MaxPlayers', 'Max players', 'number', ['min' => 1, 'max' => 254]],
            ['SaveWorldEveryMinutes', 'Autosave every (minutes)', 'number', ['min' => 0]],
            ['ServerWelcomeMessage', 'Welcome message', 'text', ['span' => 'full']],
        ],
        'Access' => [
            ['Open', 'Open join (no whitelist)', $bool],
            ['Public', 'Listed in the server browser', $bool],
            ['PauseEmpty', 'Pause when empty', $bool],
            ['GlobalChat', 'Global chat', $bool],
            ['VoiceEnable', 'In-game voice chat', $bool],
            ['UPnP', 'UPnP port forwarding', $bool],
        ],
        'Gameplay' => [
            ['PVP', 'PVP', $bool],
            ['SafetySystem', 'PVP safety toggle', $bool],
            ['PlayerSafehouse', 'Player safehouses', $bool],
            ['SleepAllowed', 'Sleep allowed', $bool],
            ['SleepNeeded', 'Sleep needed', $bool],
            ['AnnounceDeath', 'Announce player deaths', $bool],
            ['MapRemotePlayerVisibility', 'Other players on the map', 'select', ['1' => 'Hidden', '2' => 'Friends', '3' => 'Friends and nearby', '4' => 'Everyone']],
        ],
    ],

    'tabs' => [
        'general' => [
            'label' => 'General',
            'icon' => 'tabler-settings',
            'fields' => [
                ['PublicName', 'Server name', 'text'],
                ['Password', 'Join password', 'password'],
                ['MaxPlayers', 'Max players', 'number', ['min' => 1, 'max' => 254]],
                ['SaveWorldEveryMinutes', 'Autosave every (minutes)', 'number', ['min' => 0]],
                ['Public', 'Listed in the server browser', $bool],
                ['Open', 'Open join (no whitelist)', $bool],
                ['PauseEmpty', 'Pause when empty', $bool],
                ['GlobalChat', 'Global chat', $bool],
                ['ChatStreams', 'Enabled chat streams', 'text'],
                ['DisplayUserName', 'Show usernames overhead', $bool],
                ['ShowFirstAndLastName', 'Show character first and last name', $bool],
                ['VoiceEnable', 'In-game voice chat', $bool],
                ['Voice3D', '3D positional voice', $bool],
                ['VoiceMinDistance', 'Voice min distance', 'text'],
                ['VoiceMaxDistance', 'Voice max distance', 'text'],
                ['AllowCoop', 'Allow splitscreen co-op', $bool],
                ['MapRemotePlayerVisibility', 'Other players on the map', 'select', ['1' => 'Hidden', '2' => 'Friends', '3' => 'Friends and nearby', '4' => 'Everyone']],
                ['PublicDescription', 'Public description', 'textarea', ['span' => 'full']],
                ['ServerWelcomeMessage', 'Welcome message', 'text', ['span' => 'full']],
            ],
        ],
        'gameplay' => [
            'label' => 'Gameplay & safehouses',
            'icon' => 'tabler-sword',
            'fields' => [
                ['PVP', 'PVP', $bool],
                ['SafetySystem', 'PVP safety system', $bool],
                ['ShowSafety', 'Show safety skull icon', $bool],
                ['PlayerBumpPlayer', 'Player collision', $bool],
                ['KnockedDownAllowed', 'Allow player knockdown', $bool],
                ['SneakModeHideFromOtherPlayers', 'Sneaking hides from players', $bool],
                ['SleepAllowed', 'Sleep allowed', $bool],
                ['SleepNeeded', 'Sleep needed', $bool],
                ['FastForwardMultiplier', 'Sleep fast-forward multiplier', 'text'],
                ['NoFire', 'Disable fire', $bool],
                ['AnnounceDeath', 'Announce player deaths', $bool],
                ['AnnounceAnimalDeath', 'Announce animal deaths', $bool],
                ['DropOffWhiteListAfterDeath', 'Remove from whitelist on death', $bool],
                ['PlayerSafehouse', 'Player safehouses', $bool],
                ['AdminSafehouse', 'Admin-only safehouses', $bool],
                ['SafehouseAllowTrepass', 'Allow safehouse trespass', $bool],
                ['SafehouseAllowFire', 'Allow fire in safehouses', $bool],
                ['SafehouseAllowLoot', 'Allow looting in safehouses', $bool],
                ['SafehouseAllowRespawn', 'Respawn in safehouse', $bool],
                ['SafehouseAllowNonResidential', 'Allow non-residential safehouses', $bool],
                ['DisableSafehouseWhenOwnerConnected', 'Disable safehouse while the owner is online', $bool],
                ['SafehousePreventsLootRespawn', 'Safehouse prevents loot respawn', $bool],
                ['AllowDestructionBySledgehammer', 'Allow sledgehammer destruction', $bool],
                ['SledgehammerOnlyInSafehouse', 'Sledgehammer only in safehouse', $bool],
                ['Faction', 'Factions', $bool],
                ['SpeedLimit', 'Vehicle speed limit', 'text'],
                ['Seed', 'World seed', 'text'],
            ],
        ],
        'network' => [
            'label' => 'Network, RCON & backups',
            'icon' => 'tabler-network',
            'fields' => [
                ['RCONPassword', 'RCON password', 'password'],
                ['LoginQueueEnabled', 'Login queue', $bool],
                ['SteamScoreboard', 'Steam scoreboard', $bool],
                ['SteamVAC', 'Steam VAC', $bool],
                ['UPnP', 'UPnP port forwarding', $bool],
                ['BackupsOnStart', 'Back up on server start', $bool],
                ['BackupsOnVersionChange', 'Back up on version change', $bool],
                ['ResetID', 'World reset ID', 'text'],
                ['ServerPlayerID', 'Server player ID', 'text'],
                ['DiscordEnable', 'Discord bridge', $bool],
                ['DiscordToken', 'Discord bot token', 'password'],
                ['DiscordChatChannel', 'Discord chat channel', 'text'],
                ['DiscordLogChannel', 'Discord log channel', 'text'],
            ],
        ],
        'anticheat' => [
            'label' => 'Anti-cheat',
            'icon' => 'tabler-shield-check',
            'fields' => [
                ['DoLuaChecksum', 'Lua checksum', $bool],
                ['DenyLoginOnOverloadedServer', 'Deny login when the server is overloaded', $bool],
                ['AntiCheatSafety', 'Safety system', 'select', $acOptions],
                ['AntiCheatSpeed', 'Movement speed', 'select', $acOptions],
                ['AntiCheatNoClip', 'No-clip', 'select', $acOptions],
                ['AntiCheatHit', 'Combat hit', 'select', $acOptions],
                ['AntiCheatPacketException', 'Packet exception', 'select', $acOptions],
                ['AntiCheatPermission', 'Permissions', 'select', $acOptions],
                ['AntiCheatXP', 'XP gain', 'select', $acOptions],
                ['AntiCheatSafeHouse', 'Safehouse', 'select', $acOptions],
                ['AntiCheatPlayer', 'Player state', 'select', $acOptions],
                ['AntiCheatChecksum', 'File checksum', 'select', $acOptions],
            ],
        ],
    ],

    // Keys owned by other pages; shown read-only (or not at all) on Server Settings.
    'managed_elsewhere' => [
        'Mods' => 'Manage Mods',
        'WorkshopItems' => 'Manage Mods',
        'Map' => 'Spawns & Map',
        'SpawnPoint' => 'Spawns & Map',
        'SpawnItems' => 'Sandbox (starter kit)',
    ],

    // Curated sandbox fields for Easy mode, by section. Labels/options come from the sandbox schema.
    'sandbox_easy' => [
        'Zombies & world' => [
            'Zombies', 'ZombieConfig.PopulationMultiplier', 'ZombieConfig.PopulationPeakMultiplier', 'ZombieConfig.RespawnHours',
            'ZombieLore.Speed', 'ZombieLore.Transmission', 'DayLength', 'Helicopter', 'WaterShut', 'ElecShut',
            'CharacterFreePoints', 'MinutesPerPage', 'MultiHitZombies', 'Map.AllowWorldMap', 'Map.AllowMiniMap',
        ],
        'XP & loot' => [
            'MultiplierConfig.Global', 'MultiplierConfig.Fitness', 'MultiplierConfig.Strength', 'MuscleStrainFactor',
            'FoodLootNew', 'CannedFoodLootNew', 'WeaponLootNew', 'RangedWeaponLootNew', 'AmmoLootNew', 'MedicalLootNew',
            'MechanicsLootNew', 'SkillBookLoot',
        ],
    ],
];
