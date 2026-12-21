<?php

// Zařízení uživatele (#515): oznámení o novém zařízení. `:platform` je název platformy zařízení
// z `platforms` podle hodnoty v datech; platforma, která tu chybí, je oznámení bez závorky.
return [
    'new_device' => [
        'title' => 'Nové zařízení',
        'text' => 'K tvému účtu se přihlásilo nové zařízení. Jestli o něm nevíš, odhlas ho v Účtu v části Zařízení.',
        'text_with_platform' => 'K tvému účtu se přihlásilo nové zařízení (:platform). Jestli o něm nevíš, odhlas ho v Účtu v části Zařízení.',
    ],
    'platforms' => [
        'ios' => 'iPhone',
        'android' => 'Android',
    ],
];
