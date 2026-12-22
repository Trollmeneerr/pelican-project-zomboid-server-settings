<?php

return [
    /*
     * The egg variable that holds the save (world) name the server boots. Most Project Zomboid eggs use
     * SERVER_NAME; change it if yours uses a different variable.
     */
    'server_name_variable' => env('ZCM_SERVER_NAME_VARIABLE', 'SERVER_NAME'),

    /*
     * Where to look for the server's config folder (relative to the server's root), in order, when the
     * startup command has no -cachedir. Comma-separated in .env, e.g. ZCM_CONFIG_DIRS=".cache/Server,Zomboid/Server".
     */
    'config_dirs' => array_values(array_filter(array_map('trim', explode(',', (string) env('ZCM_CONFIG_DIRS', '.cache/Server,Zomboid/Server'))))),

    /*
     * Steam Web API key, only used to search the Workshop from the Zomboid Mods page. Set it in
     * Admin → Plugins → Project Zomboid Server Settings, or as ZCM_STEAM_API_KEY in .env.
     */
    'steam_api_key' => env('ZCM_STEAM_API_KEY'),

    /*
     * Keep a copy of each server's settings files (encrypted, on the panel), so the pages open while a server's machine
     * is offline and changes are sent once it is back. Set it in Admin → Plugins, or as ZCM_OFFLINE_COPY in .env.
     */
    'offline_copy' => (bool) env('ZCM_OFFLINE_COPY', false),

    'map' => [
        // DeepZoom tiles for the map picker (pzmap2dzi output). When projectzomboidmap.com publishes a new
        // build, update the folder name here; the layout (layer{floor}_files/{level}/{col}_{row}.jpg) stays the same.
        'tiles_base' => env('ZCM_MAP_TILES', 'https://tiles.projectzomboidmap.com/maps/b42.20.2-r1/base'),

        // Used when map_info.json / layer0.dzi cannot be fetched (values of the B42.20 map).
        'fallback' => [
            'w' => 2314368,
            'h' => 1019040,
            'x0' => 1036288,
            'y0' => -139296,
            'sqr' => 128,
            'tileSize' => 1024,
            'format' => 'jpg',
        ],
    ],
];
