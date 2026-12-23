<?php

// Zařízení uživatele (#515): oznámení o novém zařízení. `:platform` je název platformy zařízení
// z `platforms` podle hodnoty v datech; platforma, která tu chybí, je oznámení bez závorky.
// `email` je totéž oznámení e-mailem na adresu účtu (#244).
return [
    'new_device' => [
        'title' => 'Nové zařízení',
        'text' => 'K tvému účtu se přihlásilo nové zařízení. Jestli o něm nevíš, odhlas ho v Účtu v části Zařízení.',
        'text_with_platform' => 'K tvému účtu se přihlásilo nové zařízení (:platform). Jestli o něm nevíš, odhlas ho v Účtu v části Zařízení.',
        'email' => [
            'subject' => 'Nové zařízení u tvého účtu',
            'text' => "Ahoj,\n\nk tvému účtu v Remeslobotovi se přihlásilo nové zařízení.\n\nJestli jsi to ty, nemusíš dělat nic. Jestli o něm nevíš, otevři aplikaci a v Účtu v části Zařízení ho odhlas.",
            'text_with_platform' => "Ahoj,\n\nk tvému účtu v Remeslobotovi se přihlásilo nové zařízení (:platform).\n\nJestli jsi to ty, nemusíš dělat nic. Jestli o něm nevíš, otevři aplikaci a v Účtu v části Zařízení ho odhlas.",
        ],
    ],
    'platforms' => [
        'ios' => 'iPhone',
        'android' => 'Android',
    ],
];
