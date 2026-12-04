<?php

use App\Domain\Quarantine\FixedQuarantine;

/*
 * Karanténa bez modelu (#105) je jen pro testy a seed eval sady: v aplikaci by žádná zpráva
 * z mailu, SMS a sdílení nešla modelem. Karanténu, kterou `Inbox::screen` dostane parametrem, hlídat zvlášť
 * netřeba: jiná náhrada než karanténa modelem v aplikaci není, takže bez `FixedQuarantine` jí nic jiného nepředá.
 */
arch('karanténa bez modelu je jen v testech a v eval sadě')
    ->expect(FixedQuarantine::class)
    ->toOnlyBeUsedIn(['App\Domain\Evals', 'Tests']);
