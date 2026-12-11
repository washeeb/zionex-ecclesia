<?php

return [
    'product' => 'zoe',
    'name' => env('PRODUCT_NAME', 'ZionEX Zoe'),
    'vendor' => 'SyncLytics',
    'vendor_contact' => env('VENDOR_CONTACT', 'SyncLytics (info@synclyticsenterprisesystems.com, 024 563 6889)'),

    // Products a licence key can name, for the message when a key is for another one.
    'products' => ['zionex' => 'ZionEX', 'zoe' => 'ZionEX Zoe'],

    // Base parts (every licence) and paid extras (owner decision 2026-12-08: only when the licence names them).
    'modules' => [
        'members' => 'Members and attendance',
        'pastoral' => 'Pastoral care and prayer requests',
        'groups' => 'Groups and ministries',
        'events' => 'Events and registration',
        'communication' => 'Communication',
    ],
    'paid_extras' => [
        'giving' => 'Giving and finance',
        'projects' => 'Projects and tasks',
        'inventory' => 'Inventory',
        'media' => 'Live stream and podcast',
        'member_app' => 'Member app',
    ],

    // Church structure, from the top. A unit's parent is always higher; assemblies hold the members.
    // The last part of the plan that is built: the back office shows only permissions from parts up to this one.
    'built_part' => '10a',

    // Largest podcast episode Zoe takes, in megabytes. PHP's own upload limits (upload_max_filesize, post_max_size)
    // must be at least this; the screens show whichever is smaller.
    'podcast_max_mb' => (int) env('PODCAST_MAX_MB', 200),

    'levels' => ['head_office' => 'Head office', 'area' => 'Area', 'district' => 'District', 'assembly' => 'Assembly'],

    'license' => [
        // Production signing keys by key id (base64 Ed25519 public keys). Filled in by the release build.
        'public_keys' => array_filter(['syn-2026-1' => env('LICENSE_PUBLIC_KEY_SYN_2026_1')]),
        // Development key: trusted only outside production (keys signed with it say "dev").
        'dev_public_key' => env('LICENSE_DEV_PUBLIC_KEY'),
        'warn_days' => 30,
    ],
];
