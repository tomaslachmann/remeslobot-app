<?php

/*
 * Poskytovatelé push oznámení. Klíče a podpis tokenů (JWT pro APNs, OAuth pro FCM) zakládá a vkládá
 * zakladatel (TODO(#20)); bez nich brány nic nevolají a vrací `unconfigured`. `authorization` je
 * hotová hodnota hlavičky Authorization.
 */
return [
    // Jak dlouho po prvním novém návrhu firmy se čeká, než oznámení odejde (víc věcí naráz = jedno bzučení).
    'window_seconds' => (int) env('PUSH_WINDOW_SECONDS', 20),

    'apns' => [
        'host' => env('APNS_HOST', 'https://api.push.apple.com'),
        'topic' => env('APNS_TOPIC'),
        'authorization' => env('APNS_AUTHORIZATION'),
    ],
    'fcm' => [
        'host' => env('FCM_HOST', 'https://fcm.googleapis.com'),
        'project' => env('FCM_PROJECT_ID'),
        'authorization' => env('FCM_AUTHORIZATION'),
    ],
];
