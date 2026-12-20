<?php

use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\AskForDecision\InAnswer\QuestionInAnswer;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\WaitingStep\WaitingStepNote;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;

/*
 * Fakt o čekajícím kroku ve výsledku nástroje (rozhodnutí zakladatele 9. 12. a 20. 12. 2026: Bára nemluví o mechanice
 * karet, řeší se to jednou). Jádro tahu připojí k výsledku s čekající kartou větu z dat karty; že ji připojí u každého
 * výsledku v tahu, hlídá `ToolMemoryCardMarkerTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | čekající karta bez podpisu | za textem „stačí, když ho řekne v rozhovoru“ a id pro nástroje |
 * | čekající karta s podpisem (`requires_signature`) | za textem „ano v telefonu (Face ID nebo kód)“ a id |
 * | výsledek bez čekající karty, chyba | beze změny, karta se nečte |
 * | sdílené věty výsledků a popisů pro model | bez slovníku mechaniky (karta, tlačítko, schválit, podpis) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->company = Companies::create('Novák instalatérství');
    $this->room = Proposals::room($this->company);
    $this->note = fn (ToolOutcome $outcome): string => app(WaitingStepNote::class)->noted($outcome, $this->company->id)->text;
});

it('karta bez podpisu: za textem je, že stačí jeho ano v rozhovoru, a id pro nástroje', function () {
    $card = Proposals::approval($this->company, $this->room);

    expect(($this->note)((new ToolOutcome('Hotovo.'))->waitingCard($card)))
        ->toBe('Hotovo. '.WaitingStepNote::BY_WORD.' '.sprintf(ToolOutcome::CARD_ID, $card));
});

it('karta s podpisem: za textem je ano v telefonu, ne věta „stačí říct ano“', function () {
    $card = Proposals::approval($this->company, $this->room, requiresSignature: true);

    expect(($this->note)((new ToolOutcome('Hotovo.'))->waitingCard($card)))
        ->toBe('Hotovo. '.WaitingStepNote::IN_PHONE.' '.sprintf(ToolOutcome::CARD_ID, $card))
        ->not->toContain(WaitingStepNote::BY_WORD);
});

it('výsledek bez čekající karty a chyba zůstanou beze změny', function () {
    $card = Proposals::approval($this->company, $this->room);

    expect(($this->note)(new ToolOutcome('Hotovo.')))->toBe('Hotovo.')
        ->and(($this->note)(ToolOutcome::error('Nešlo to.')->waitingCard($card)))->toBe('Nešlo to.');
});

it('sdílené věty pro model nemluví o mechanice karet', function (string $sentence) {
    expect(mb_strtolower($sentence))->not->toContain('kart')->not->toContain('tlačít')->not->toContain('schvál')->not->toContain('podpis');
})->with([
    'čeká bez podpisu' => [WaitingStepNote::BY_WORD],
    'čeká s podpisem' => [WaitingStepNote::IN_PHONE],
    'id pro nástroje' => [ToolOutcome::CARD_ID],
    'znění karty' => [CardInResult::ON_CARD],
    'návrh čeká' => [ProposeDecision::PENDING],
    'zpráva zákazníkovi čeká' => [CustomerCard::PENDING],
    'popis: odpověď větou' => [CardAnswerHints::ON_CARD_OR_HERE],
    'popis: odpověď v telefonu' => [CardAnswerHints::IN_PHONE_SIGNED],
    'co říct u podpisu' => [CardAnswerHints::IN_PHONE],
    'otázka v odpovědi' => [QuestionInAnswer::ASKED],
    'paměť: nepřehrává se' => [ToolMemoryBlock::MARKER_INPUT_ONLY],
]);
