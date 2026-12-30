<?php

return [

    // Alerts on phones, in the ServerOS app, sent through Apple's push
    // service (APNs). It needs a key from the Apple Developer account the app
    // is published from, so only ServerOS's own panel can send them. Until
    // all three are set, nothing is sent and nobody is offered it.
    'apns' => [
        // The .p8 key's contents, as they are or base64-encoded.
        'private_key' => env('APNS_PRIVATE_KEY'),
        'key_id' => env('APNS_KEY_ID'),
        'team_id' => env('APNS_TEAM_ID'),
        // The apps the key may send to. A phone says which one it is.
        'apps' => array_values(array_filter(array_map('trim', explode(',', (string) env('APNS_APPS', 'com.serveros.app,com.serveros.app.preview'))))),
    ],

];
