<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Tools\AnswerCard\AnswerCardTool;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\WriteCustomer\Waiting\WaitingOwnText;
use App\Domain\Assistant\WaitingStep\WaitingStepNote;
use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\CardOutcomeWaits;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\Assistant\WriteCustomerScene;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Jedna odpověď řemeslníka, jeden odesílatel k zákazníkovi (#1819; zakladatel 24. 12. 2026: „Ano, opravit hned jako jádro
 * (Doporučeno)“). Odpověď na otázku položenou kvůli zákazníkovi předává navazující tah; dokud ji předává, nebo dokud z ní
 * čeká zpráva na ano řemeslníka, `write_customer` témuž zákazníkovi nic nepřipraví ani nepošle (živé přehrání #2336, K4a:
 * k jedné slevě čekaly dvě skoro stejné zprávy). Sleva ťuknutím (K4c, K4d) je v `DiscountQuoteVersionTest`.
 *
 * | Situace | `write_customer` témuž zákazníkovi |
 * |---|---|
 * | odpověď větou na kartu a zpráva v témž tahu (K4a) | nic, fakt „už předáváš“; kontrola se neplatí; navazující tah jeden |
 * | ťuknutí na kartu, navazující tah ještě neběžel | nic, týž fakt |
 * | předání zavřené v rozhovoru se vzkazem a zpráva v témž tahu | nic, týž fakt |
 * | navazující tah dal zprávu řemeslníkovi ke schválení | nic, fakt se zněním čekající zprávy a jejím id |
 * | tu zprávu řemeslník schválil | odejde |
 * | navazující tah odpověď poslal rovnou | odejde |
 * | předání zavřené bez vzkazu | odejde |
 * | jiný zákazník | odejde |
 * | odpověď starší než hodina, tah k ní neskončil | odejde |
 */

uses(CleanDatabase::class);

const OCS_YES = 'Ano, dám slevu 10 %';

const OCS_TEXT = 'Pan Hájek souhlasí se slevou 10 %.';

const OCS_RELAYED = 'Řemeslník vám dá slevu 10 %.';

beforeEach(function () {
    Proposals::registerTestModules();
    CardOutcomeWaits::install();
    TradesmanTurns::install();
    WriteCustomerScene::install();
    Queue::fake();
    Outbound::at('2026-11-09 10:00');
    $this->scene = Appointments::scene();
    Rules::messagesDefault($this->scene->company);
    app(EventConsumers::class)->run();
    $this->novakova = WriteCustomerScene::introduced($this->scene, 'Jana Nováková', '+420777555444', 'Dostanu slevu?');
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Zákaznice se ptala na slevu a Bára se kvůli ní zeptala řemeslníka; vrátí ID karty. */
function ocsAsked(mixed $test): string
{
    $card = CardAnswers::ask($test->scene->company, $test->novakova['room'], [OCS_YES, 'Ne']);
    // Píše aspoň sekundu po vzniku karty: na kartu ze stejné sekundy odpovídat nemohl a hodiny testu stojí.
    $test->travel(1)->seconds();

    return $card;
}

/** Volání `write_customer` zákaznici (nebo jinému jménu). @return Closure(Prompt): Reply */
function ocsWrite(mixed $test, string $name = 'Jana Nováková'): Closure
{
    return WriteCustomerScene::write($test->scene, ['name' => $name, 'text' => OCS_TEXT]);
}

/** Řemeslník napíše a Bára zkusí zákaznici napsat sama; vrátí výsledek volání, doslova i s id. */
function ocsWrites(mixed $test, string $said = 'Napiš jí, že tu slevu dostane.'): string
{
    $model = TradesmanTurns::ask($test->scene, $said, [ocsWrite($test), ReplyTurns::checkPasses(), Reply::withText('Dobře.')]);

    return ocsResult($model);
}

/** Výsledek posledního volání nástroje v tahu (vždy `write_customer`), doslova i s id. */
function ocsResult(FakeModel $model): string
{
    return explode("\n\n", ReplyTurns::lastResult(array_last(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === Prompt::PURPOSE_TURN))))[0];
}

/** @return list<string> znění zpráv, které Bára zákazníkům napsala */
function ocsBodies(mixed $test): array
{
    return array_map(fn (RoomMessage $message) => $message->body, WriteCustomerScene::sent($test->scene));
}

/** @return list<string> ID karet schválení firmy */
function ocsApprovals(mixed $test): array
{
    return array_map(fn (object $card) => $card->id, FollowUpTurns::cards($test->scene->company));
}

it('K4a: odpověď větou na kartu a zpráva zákaznici v témž tahu: zpráva nevznikne, odpověď předá jen navazující tah', function () {
    $card = ocsAsked($this);

    $model = TradesmanTurns::ask($this->scene, 'Ano, dej jí těch 10 %.', [
        Reply::withToolCall(AnswerCardTool::NAME, ['proposal_id' => $card, 'said' => 'Ano, dej jí těch 10 %.', 'answer' => ['option' => OCS_YES]], id: 'call_answer'),
        ocsWrite($this), Reply::withText('Slevu jsem zapsala a předám jí to.'),
    ]);
    Turns::drainEvents();

    expect(ocsResult($model))->toBe(WaitingOwnText::RELAYING)
        ->and(count(array_filter($model->prompts(), fn (Prompt $prompt) => $prompt->purpose === InitiatedMessageCheck::NAME)))->toBe(0)
        ->and(ocsApprovals($this))->toBe([])
        ->and(ocsBodies($this))->toBe([])
        ->and(Queue::pushed(RunFollowUpTurn::class, fn (RunFollowUpTurn $job) => $job->proposalId === $card))->toHaveCount(1);
});

it('ťuknutí na kartu, navazující tah ještě neběžel: další zpráva zákaznici nevznikne', function () {
    CardAnswers::answer($this->scene, ocsAsked($this), ['option' => OCS_YES]);

    expect(ocsWrites($this))->toBe(WaitingOwnText::RELAYING)
        ->and(ocsApprovals($this))->toBe([])
        ->and(ocsBodies($this))->toBe([]);
});

it('předání zavřené v rozhovoru se vzkazem a zpráva v témž tahu: zpráva nevznikne', function () {
    $handoff = FollowUpTurns::handoff($this->scene->company, $this->novakova['room']);
    $this->travel(1)->seconds();

    $model = TradesmanTurns::ask($this->scene, FollowUpTurns::DISCOUNT, [
        Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $handoff, 'said' => FollowUpTurns::DISCOUNT, 'tell_customer' => true], id: 'call_close'),
        ocsWrite($this), Reply::withText('Předám jí to.'),
    ]);
    Turns::drainEvents();

    expect(ocsResult($model))->toBe(WaitingOwnText::RELAYING)
        ->and(ocsApprovals($this))->toBe([])
        ->and(ocsBodies($this))->toBe([]);
    Queue::assertPushed(RunFollowUpTurn::class, 1);
});

it('navazující tah dal zprávu řemeslníkovi ke schválení: další zpráva nevznikne, model dostane její znění a id; po jeho ano odejde', function () {
    CardAnswers::answer($this->scene, ocsAsked($this), ['option' => OCS_YES]);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call(OCS_RELAYED, [['kind' => 'relayed_discount']]), ReplyTurns::checkPasses()]);
    [$waiting] = ocsApprovals($this);

    expect(ocsWrites($this))->toBe(sprintf(WaitingOwnText::WAITS, OCS_RELAYED, WaitingStepNote::BY_WORD, sprintf(ToolOutcome::CARD_ID, $waiting)))
        ->and(ocsApprovals($this))->toBe([$waiting])
        ->and(ocsBodies($this))->toBe([]);

    CardAnswers::answer($this->scene, $waiting, ['decision' => 'approve']);
    ocsWrites($this, 'A napiš jí to ještě jednou.');

    expect(ocsBodies($this))->toBe([OCS_RELAYED, OCS_TEXT]);
});

it('navazující tah odpověď poslal rovnou: další zpráva zákaznici odejde', function () {
    CardAnswers::answer($this->scene, ocsAsked($this), ['option' => OCS_YES]);
    FollowUpTurns::run(FollowUpTurns::job(), [ReplyTurns::call('Ozveme se vám.'), ReplyTurns::checkPasses()]);

    ocsWrites($this);

    expect(ocsBodies($this))->toBe(['Ozveme se vám.', OCS_TEXT]);
});

it('předání zavřené bez vzkazu nic nepředává: zpráva zákaznici odejde', function () {
    $handoff = FollowUpTurns::handoff($this->scene->company, $this->novakova['room']);
    $this->travel(1)->seconds();

    TradesmanTurns::ask($this->scene, 'Tu slevu jí dám, napíšu jí sám. A napiš jí, že souhlasím.', [
        Reply::withToolCall(CloseHandoffTool::NAME, ['proposal_id' => $handoff, 'said' => 'Tu slevu jí dám, napíšu jí sám.', 'tell_customer' => false], id: 'call_close'),
        ocsWrite($this), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem jí to.'),
    ]);

    expect(ocsBodies($this))->toBe([OCS_TEXT]);
    FollowUpTurns::assertNoJob();
});

it('jinému zákazníkovi zpráva odejde, i když se zákaznici odpověď předává', function () {
    WriteCustomerScene::introduced($this->scene, 'Petr Dvořák', '+420777666555');
    CardAnswers::answer($this->scene, ocsAsked($this), ['option' => OCS_YES]);

    TradesmanTurns::ask($this->scene, 'Dvořákovi napiš, že slevu dostane.', [ocsWrite($this, 'Petr Dvořák'), ReplyTurns::checkPasses(), Reply::withText('Napsala jsem mu to.')]);

    expect(ocsBodies($this))->toBe([OCS_TEXT]);
});

it('odpověď starší než hodina, ke které navazující tah neskončil, další zprávu nedrží', function () {
    $card = ocsAsked($this);
    CardAnswers::answer($this->scene, $card, ['option' => OCS_YES]);
    // Hodiny testu stojí: odpověď se posune do minulosti místo skoku času, který by v tahu přidal další volání modelu.
    DB::connection('pgsql_owner')->table('proposals')->where('id', $card)->update(['answered_at' => DB::raw("answered_at - interval '61 minutes'")]);

    ocsWrites($this);

    expect(ocsBodies($this))->toBe([OCS_TEXT]);
});
