<?php

return [
    // Ovladač portu e-mailu z registru App\Domain\Email\Drivers (#244): `fake` (výchozí, nikam neposílá, lokálně
    // píše do logu). Ovladač Amazon SES přijde v dalším dílu #244.
    'driver' => env('EMAIL_DRIVER', 'fake'),
];
