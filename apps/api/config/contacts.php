<?php

return [
    // Bez nastaveného tajemství jsou kontakty nedostupné; APP_KEY se nepoužívá.
    'master_secret' => env('CONTACTS_MASTER_SECRET'),
];
