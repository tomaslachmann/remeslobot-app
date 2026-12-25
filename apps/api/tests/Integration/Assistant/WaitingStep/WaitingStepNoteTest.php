<?php

use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Modes\Tradesman\Writing\TradesmanWriting;
use App\Domain\Assistant\ToolMemory\ToolMemoryBlock;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\AskForDecision\InAnswer\QuestionInAnswer;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\CustomerCard\CustomerCard;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\WithdrawProposal\WithdrawProposalTool;
use App\Domain\Assistant\Tools\WriteCustomer\Waiting\WaitingOwnText;
use App\Domain\Assistant\WaitingStep\WaitingStepNote;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
 * | čekající karta s podpisem a žádostí o podpis (vznikla v tahu řemeslníka) | za textem „ano v telefonu (Face ID nebo kód), telefon mu ho nabídne sám“ a id |
 * | čekající karta s podpisem bez žádosti (třeba z Hlídače) | za textem, že ano potvrdí ještě v telefonu, bez „nabídne sám“ |
 * | věty o čekajícím kroku | říkají výslovně, že čekají na ano řemeslníka, ne „jeho“ (review #2153 S1) |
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

it('karta s podpisem a žádostí o podpis: za textem je ano v telefonu, který ho nabídne sám', function () {
    $card = Proposals::approval($this->company, $this->room, requiresSignature: true);
    $hash = CompanyContext::run($this->company->id, fn () => Proposal::query()->whereKey($card)->value('payload_hash'));
    DB::connection(Connections::OWNER)->table('proposals')->where('id', $card)->update(['signature_request' => json_encode(
        ['requested_by' => (string) Str::uuid7(), 'requested_at' => now()->toIso8601ZuluString(), 'said' => null, 'payload_hash' => $hash], JSON_THROW_ON_ERROR,
    )]);

    expect(($this->note)((new ToolOutcome('Hotovo.'))->waitingCard($card)))
        ->toBe('Hotovo. '.WaitingStepNote::IN_PHONE.' '.sprintf(ToolOutcome::CARD_ID, $card));
});

it('karta s podpisem bez žádosti o podpis: ano potvrdí v telefonu, ale netvrdí se, že mu ho telefon už nabízí', function () {
    $card = Proposals::approval($this->company, $this->room, requiresSignature: true);

    expect(($this->note)((new ToolOutcome('Hotovo.'))->waitingCard($card)))
        ->toBe('Hotovo. '.WaitingStepNote::IN_PHONE_AFTER_YES.' '.sprintf(ToolOutcome::CARD_ID, $card));
});

it('věty o čekajícím kroku říkají, na čí ano se čeká', function (string $sentence) {
    expect($sentence)->toContain('ano')->toContain('řemeslník')->not->toContain('jeho ano');
})->with([
    'bez podpisu' => [WaitingStepNote::BY_WORD],
    's žádostí o podpis' => [WaitingStepNote::IN_PHONE],
    's podpisem bez žádosti' => [WaitingStepNote::IN_PHONE_AFTER_YES],
    'popis: odpověď větou' => [CardAnswerHints::ON_CARD_OR_HERE],
    'popis: odpověď v telefonu' => [CardAnswerHints::IN_PHONE_SIGNED],
]);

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
    'čeká s podpisem bez žádosti' => [WaitingStepNote::IN_PHONE_AFTER_YES],
    'id pro nástroje' => [ToolOutcome::CARD_ID],
    'znění karty' => [CardInResult::ON_CARD],
    'návrh čeká' => [ProposeDecision::PENDING],
    'zpráva zákazníkovi čeká' => [CustomerCard::PENDING],
    'zpráva z tahu řemeslníka čeká na souhlas' => [TradesmanWriting::ALREADY_PENDING],
    'odpověď větou zapsaná' => [AnswerCardTool::ANSWERED],
    'odpověď větou vyřízená' => [AnswerCardTool::SETTLED],
    'odpověď větou bez příkazu' => [AnswerCardTool::SETTLED_WITHOUT_COMMAND],
    'odpověď větou k předání' => [AnswerCardTool::SETTLED_RELAYED],
    'odpověď větou, předá ji sama' => [AnswerCardTool::SETTLED_RELAYS],
    'odpověď větou probíhá' => [AnswerCardTool::PENDING],
    'odpověď větou patří jinému nástroji' => [AnswerCardTool::CLOSES_ELSEWHERE],
    'odpověď už předává sama' => [WaitingOwnText::RELAYING],
    'vzato zpátky' => [WithdrawProposalTool::WITHDRAWN],
    'zpráva nevznikla' => [TradesmanWriting::AFTER_CANDIDATES],
    'odpověď větou chce telefon' => [AnswerCardTool::SIGNATURE_REQUESTED],
    'popis: odpověď větou' => [CardAnswerHints::ON_CARD_OR_HERE],
    'popis: odpověď v telefonu' => [CardAnswerHints::IN_PHONE_SIGNED],
    'co říct u podpisu' => [CardAnswerHints::IN_PHONE],
    'otázka v odpovědi' => [QuestionInAnswer::ASKED],
    'paměť: nepřehrává se' => [ToolMemoryBlock::MARKER_INPUT_ONLY],
]);
