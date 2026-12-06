<?php

/*
|--------------------------------------------------------------------------
| 4CESO colour palettes
|--------------------------------------------------------------------------
|
| The site palette is chosen in the CMS (website_contents key "site_theme") and applies to the public
| pages and to every user who has not picked a personal palette in Profile Settings (users.theme).
|
| dark      header / navigation / hero background
| dark_2    sidebar and footer background
| accent    highlights, active menu item, primary buttons
| on_accent text colour on top of the accent
| surface   page background of the portals
|
*/

return [

    'default' => 'black_yellow',

    'palettes' => [
        'black_yellow' => [
            'name' => 'Black & Yellow',
            'dark' => '#111214', 'dark_2' => '#1c1d21', 'accent' => '#ffcc00', 'on_accent' => '#111214', 'surface' => '#f4f5f7',
        ],
        'teal_navy' => [
            'name' => 'Teal & Navy (4CESO emblem)',
            'dark' => '#0b3a5c', 'dark_2' => '#082a44', 'accent' => '#22b8c9', 'on_accent' => '#062033', 'surface' => '#f2f7f9',
        ],
        'ceso_blue' => [
            'name' => 'CESO Classic Blue',
            'dark' => '#0a3d62', 'dark_2' => '#0f172a', 'accent' => '#2563eb', 'on_accent' => '#ffffff', 'surface' => '#f4f6f8',
        ],
        'forest_green' => [
            'name' => 'Forest Green',
            'dark' => '#14532d', 'dark_2' => '#0d3a1f', 'accent' => '#4ade80', 'on_accent' => '#052e16', 'surface' => '#f3f7f4',
        ],
        'maroon_gold' => [
            'name' => 'Maroon & Gold',
            'dark' => '#5b0f1b', 'dark_2' => '#3f0a13', 'accent' => '#f2b632', 'on_accent' => '#2b0a0f', 'surface' => '#f8f5f3',
        ],
        'royal_purple' => [
            'name' => 'Royal Purple',
            'dark' => '#3b1f6e', 'dark_2' => '#2a1550', 'accent' => '#c4b5fd', 'on_accent' => '#1e1036', 'surface' => '#f6f4fa',
        ],
    ],

];
