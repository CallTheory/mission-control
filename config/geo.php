<?php

/*
 * Map regions.
 *
 * The region editor draws its map from a standard XYZ tile server. The default is
 * OpenStreetMap's public server, which is fine for the light use of a few people
 * editing regions; its policy forbids heavy use. A self-hosted install can point
 * at another provider (MapTiler, Stadia, its own tile server) here.
 */
return [

    'tiles' => [
        'url' => env('MAP_TILE_URL', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png'),
        'attribution' => env('MAP_TILE_ATTRIBUTION', '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'),
        'max_zoom' => (int) env('MAP_TILE_MAX_ZOOM', 19),
    ],

];
