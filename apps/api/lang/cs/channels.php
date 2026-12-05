<?php

// Jak kanál zprávy říct ve větě o odeslání (#277): „Vystavit fakturu … a poslat ji zákazníkovi SMS?“, „Odkaz na fakturu
// odešel zákazníkovi do výlohy.“ Klíč je jméno kanálu z registru kanálů; každý registrovaný kanál musí mít řádek
// (`PortalMessages::via()`), ať nový kanál nespadne do věty jako kód.
return [
    'via' => [
        'storefront' => 'do výlohy',
        'sms' => 'SMS',
        'email' => 'e-mailem',
        'phone' => 'telefonem',
        'share' => 'sdílením',
        'portal' => 'do portálu',
    ],
];
