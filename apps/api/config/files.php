<?php

return [
    // Disk musí být soukromý, sdílený mezi procesy a mimo veřejné adresáře.
    'root' => env('FILE_STORAGE_ROOT'),

    // Antivirová kontrola (#160): adaptér z registru App\Domain\Files\Scanning (`clamav` nebo `fake`).
    'scanner' => env('FILES_SCANNER', 'clamav'),

    // Noční okno údržby (rozhodnutí v #160): aktualizace databáze virů, nahrávání se odmítne,
    // kontroly počkají. Délka 30 min je moje rozhodnutí (implementace). Stejné proměnné čte
    // služba `clamav-update` v docker-compose.
    'maintenance' => [
        // Vypnuté jen v testech (phpunit.xml), aby sada nezávisela na denní době; v provozu zapnuté.
        'enabled' => (bool) env('FILES_MAINTENANCE_ENABLED', true),
        'start' => env('FILES_MAINTENANCE_START', '01:00'),
        'minutes' => (int) env('FILES_MAINTENANCE_MINUTES', 30),
        'timezone' => env('FILES_MAINTENANCE_TIMEZONE', 'Europe/Prague'),
    ],

    // ClamAV (`clamd`) jako služba `clamav` v docker-compose na stejném serveru.
    'clamav' => [
        'host' => env('CLAMAV_HOST', 'clamav'),
        'port' => (int) env('CLAMAV_PORT', 3310),
        'timeout' => (int) env('CLAMAV_TIMEOUT', 50),
    ],
];
