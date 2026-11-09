<?php

use App\Domain\Crystallization\Block;
use App\Domain\Crystallization\Sentences\SentenceKinds;
use App\Domain\Crystallization\Sentences\ValueContext;
use App\Domain\Dictation\Passes\PassPrompt;
use App\Support\Time\Timezone;

/*
 * Otázka průchodu diktátu (#758): Bára slyší den, datum i s rokem a čas v pásmu firmy, doslova.
 */

it('otázka nese den, datum s rokem a čas v pásmu firmy', function (string $instant, string $timezone, string $spoken) {
    $system = (new PassPrompt(new SentenceKinds([])))->system(new Block, new ValueContext(new DateTimeImmutable($instant), Timezone::fromName($timezone)));

    expect($system)->toBe("Teď je {$spoken} (pásmo firmy {$timezone}).\n\nBlok:\n".'{"sentence_kind":null,"rows":[],"slots":[]}');
})->with([
    'zimní čas' => ['2026-11-09T13:05:00Z', 'Europe/Prague', 'pondělí 9. 11. 2026, 14:05'],
    'letní čas' => ['2026-07-15T06:30:00Z', 'Europe/Prague', 'středa 15. 7. 2026, 8:30'],
    'silvestr v UTC je ve firmě už nový rok' => ['2026-12-31T23:30:00Z', 'Europe/Prague', 'pátek 1. 1. 2027, 0:30'],
    'jiné pásmo' => ['2026-11-09T13:05:00Z', 'Asia/Tokyo', 'pondělí 9. 11. 2026, 22:05'],
]);
