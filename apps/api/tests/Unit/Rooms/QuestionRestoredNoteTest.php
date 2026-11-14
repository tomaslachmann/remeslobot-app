<?php

use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Rooms\Outbound\Questions\Notes\Cards\QuestionRestoredNote;

/** Věta o obnovené otázce (#794) mluví v rodě a čísle: persona říká, kdo ji vrátil, počet, kolik otázek. */
it('věta o obnovení je v rodě persony a v čísle podle počtu otázek', function (AssistantGender $gender, int $count, string $expected) {
    $sentence = (new QuestionRestoredNote)->sentence(new AssistantPersona('Bára', $gender, TradesmanAddress::Informal), $count);

    expect($sentence)->toBe($expected);
})->with([
    'žena, jedna' => [AssistantGender::Female, 1, 'Vrátila jsem původní otázku, na kterou jsem se ptala dřív, protože se vrátilo přiřazení.'],
    'žena, víc' => [AssistantGender::Female, 2, 'Vrátila jsem původní otázky, na které jsem se ptala dřív, protože se vrátilo přiřazení.'],
    'muž, jedna' => [AssistantGender::Male, 1, 'Vrátil jsem původní otázku, na kterou jsem se ptal dřív, protože se vrátilo přiřazení.'],
    'muž, víc' => [AssistantGender::Male, 2, 'Vrátil jsem původní otázky, na které jsem se ptal dřív, protože se vrátilo přiřazení.'],
]);
