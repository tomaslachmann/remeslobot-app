<?php

/*
 * Čtení odpovědí parťáka nahlas (#2446). Co se čte a jakým hlasem, říká API; převod na zvuk, jeho model, region
 * a styl má služba `voice` (docker-compose.yml).
 */
return [
    'language' => env('SPEECH_LANGUAGE', 'cs-CZ'),

    // Hlas poskytovatele podle dvojice jméno a hlas (`AssistantPair`); prázdný = parťák se nahlas nečte. Kore je hlas
    // ze spiku #18, ostatní tři zakladatel teprve vybere poslechem.
    'voices' => [
        'bara' => env('SPEECH_VOICE_BARA', 'Kore'),
        'eva' => env('SPEECH_VOICE_EVA'),
        'tomas' => env('SPEECH_VOICE_TOMAS'),
        'petr' => env('SPEECH_VOICE_PETR'),
    ],
];
