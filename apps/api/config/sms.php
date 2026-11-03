<?php

return [
    // Ovladač portu SMS z registru App\Domain\Sms\Drivers. Zatím jen `fake` (nikam neposílá,
    // lokálně píše do logu); skutečného operátora zavede #17.
    'driver' => env('SMS_DRIVER', 'fake'),
];
