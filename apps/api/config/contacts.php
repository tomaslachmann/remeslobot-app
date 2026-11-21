<?php

return [
    // Bez nastaveného tajemství jsou kontakty nedostupné (`contacts/key` skončí 500); APP_KEY se nepoužívá.
    // Vygeneruj ho `openssl rand -hex 32` a nastav jen v prostředí serveru, nikdy v repu.
    'master_secret' => env('CONTACTS_MASTER_SECRET'),
];
