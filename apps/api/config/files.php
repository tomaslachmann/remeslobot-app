<?php

return [
    // Disk musí být soukromý, sdílený mezi procesy a mimo veřejné adresáře.
    'root' => env('FILE_STORAGE_ROOT'),

    // Antivirová kontrola (#160): adaptér z registru App\Domain\Files\Scanning (`clamav` nebo `fake`).
    'scanner' => env('FILES_SCANNER', 'clamav'),

    // ClamAV (`clamd`) jako služba `clamav` v docker-compose na stejném serveru.
    'clamav' => [
        'host' => env('CLAMAV_HOST', 'clamav'),
        'port' => (int) env('CLAMAV_PORT', 3310),
        'timeout' => (int) env('CLAMAV_TIMEOUT', 30),
    ],
];
