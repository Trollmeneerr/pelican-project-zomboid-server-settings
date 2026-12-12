<?php

return [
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
