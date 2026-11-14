<?php

// Spike #1006 (dočasné): firma, za kterou PoC hlasu volá naše nástroje. Bez ní endpointy vrací 404.
return [
    'company_id' => env('PHONE_POC_COMPANY_ID'),
];
