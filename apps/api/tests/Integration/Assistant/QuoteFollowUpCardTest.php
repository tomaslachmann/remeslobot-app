<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Assistant\Tools\ChangePriceListItemPrice\ChangePriceListItemPriceTool;
use App\Domain\Assistant\Tools\NotifyTradesman\NotifyTradesmanTool;
use App\Domain\Assistant\Tools\WakeSubject\WakeSubjectTool;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Quotes\Actions\WithdrawQuote;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpKey;
use App\Domain\Quotes\Messages\FollowUp\QuoteFollowUpTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rules\Actions\EndRule;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\BriefingTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\PriceList;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Quotes;
use Tests\Support\Rules;

/*
 * Karta s připomenutím nabídky (#56): bez povolení v dohodě o připomínání nabídek se Bára nejdřív zeptá. Scéna a tah jsou
 * společné s `QuoteFollowUpTest` ({@see QuoteFollowUps}).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „zeptej se“ u nabídek, jen u toho zákazníka, později u peněz (firma, nebo jen on), ve všem, nebo dohoda zrušená | karta s textem a odkazem; po schválení odejde hned, s odkazem |
 * | po kartě se chce model v témž zamyšlení zeptat, oznámit nebo napsat | nic z toho: kartou zamyšlení končí, rozhodnutí `acted` |
 * | porada nad firmou: karta k ceníku a pak další věc | porada pokračuje, jde přes víc věcí |
 * | „zeptej se“ jen u jiného zákazníka | odejde samo |
 * | karta čeká, nabídka přijatá / odmítnutá / stažená / upravená a neodeslaná / nová verze | karta se stáhne sama (důvod `system`); schválení dřív, než log změnu zpracuje, nic nepošle |
 * | karta čeká, změní se jiná nabídka téhož zákazníka | karta čeká dál |
 * | schválené na ráno, mezitím zákaz o nabídkách / o penězích | ráno neodejde |
 * | schválené na ráno, mezitím upravená a neodeslaná nabídka | ráno neodejde (`quote_not_awaiting`) |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    ['company' => $this->company, 'agreed' => $this->agreed, 'novak' => $this->novak, 'room' => $this->room, 'job' => $this->job] = QuoteFollowUps::scene();
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Čekající nabídka, dohoda „zeptej se“ o připomínání nabídek a karta s připomenutím; vrátí ID nabídky. */
function followUpWaitingCard(object $test): string
{
    // Konzumenti logu začínají od teď, ať události nabídky zpracují.
    Turns::drainEvents();
    $quote = QuoteFollowUps::quote($test->company, $test->job, $test->novak);
    QuoteFollowUps::agree($test->company, $test->agreed, ['quote_follow_ups' => 'ask']);
    QuoteFollowUps::thought($test->company, $test->job, $quote);

    return $quote;
}

it('bez povolení v dohodě o připomínání nabídek: karta s textem a odkazem, po schválení odejde hned a s odkazem', function (Closure $agreements) {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    $agreements($this->company, $this->agreed, $this->novak);

    QuoteFollowUps::thought($this->company, $this->job, $quote);
    $before = QuoteFollowUps::sent($this->company, $this->room);
    $reply = QuoteFollowUps::card($this->company)->payload['command']['input']['reply'];
    $settled = QuoteFollowUps::approve($this->company);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    Outbound::dispatch('2026-11-23 10:05');

    expect($before)->toBe([])
        ->and($reply)->toEqual(['text' => QuoteFollowUps::TEXT, 'template' => QuoteFollowUpTemplate::NAME, 'ids' => ['quote' => $quote], 'link' => ['kind' => PortalMessageLink::NAME, 'ref' => QuoteFollowUps::sentLink($this->company)]])
        ->and(array_column(QuoteFollowUps::cards($this->company), 0))->toBe(['approval'])
        ->and($settled->outcome)->toBe(SettlementOutcome::Approved)
        ->and([$queued->initiated_by, $queued->link_kind, $queued->link_ref])->toBe([InitiatedBy::Tradesman, PortalMessageLink::NAME, QuoteFollowUps::sentLink($this->company)])
        ->and(QuoteFollowUpKey::revisionOf((string) $queued->idempotency_key))->toBe(Quotes::revision($this->company, $quote)->id)
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Sent);
})->with([
    'nabídky „zeptej se“' => [fn (Company $company, array $agreed) => QuoteFollowUps::agree($company, $agreed, ['quote_follow_ups' => 'ask'])],
    '„zeptej se“ jen u tohohle zákazníka' => [fn (Company $company, array $agreed, string $person) => Rules::id(Rules::agree($company, 'autonomy', 'person', $person, Rules::COMPOSED, ['level' => 'ask', 'area' => 'quote_follow_ups']))],
    'výchozí „nabídky sama“ a potom „u peněz se ptej“' => [fn (Company $company, array $agreed) => QuoteFollowUps::agree($company, $agreed, ['money' => 'ask'])],
    '„u peněz se ptej“ jen u tohohle zákazníka' => [fn (Company $company, array $agreed, string $person) => Rules::id(Rules::agree($company, 'autonomy', 'person', $person, Rules::COMPOSED, ['level' => 'ask', 'area' => 'money']))],
    '„ve všem se nejdřív zeptej“' => [fn (Company $company) => Rules::id(Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask']))],
    'řemeslník dohodu zrušil' => [fn (Company $company, array $agreed) => expect(CompanyActions::run($company, new EndRule($agreed['quote_follow_ups']), actor: Rules::tradesman($company))->ok())->toBeTrue()],
]);

it('po kartě s připomenutím model k téže věci nic dalšího neudělá: jedna karta, žádná otázka ani zpráva, rozhodnutí acted s kartou', function (Reply $next) {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    QuoteFollowUps::agree($this->company, $this->agreed, ['quote_follow_ups' => 'ask']);

    $model = QuoteFollowUps::thought($this->company, $this->job, $quote, $next);
    $decision = CompanyContext::run($this->company->id, fn () => AssistantDecision::query()->sole());

    expect($model->prompts())->toHaveCount(1)
        ->and(array_column(QuoteFollowUps::cards($this->company), 0))->toBe(['approval'])
        ->and(QuoteFollowUps::sent($this->company, $this->room))->toBe([])
        ->and([$decision->kind, $decision->proposal_id])->toBe([DecisionKind::Acted, QuoteFollowUps::card($this->company)->id]);
})->with([
    'otázka na totéž' => [fn () => Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => 'Mám Novákovi nabídku připomenout?'], id: 'call_ask')],
    'oznámení o kartě' => [fn () => Reply::withToolCall(NotifyTradesmanTool::NAME, ['text' => 'Novák na nabídku nereagoval.'], id: 'call_notice')],
    'druhá zpráva zákazníkovi' => [fn () => Reply::withToolCall(WriteCustomerTool::NAME, ['text' => 'Dobrý den, díval jste se na nabídku?', 'topic' => 'messages'], id: 'call_write')],
]);

// Porada není zamyšlení u jedné věci: karta k jedné z nich ostatní nezastaví.
it('porada nad firmou po kartě pokračuje dalšími věcmi: karta k ceníku vznikne a zákazníka ještě probudí', function () {
    PriceList::acceptSignatures();
    $item = PriceList::confirmedItem($this->company, 'Pokládka vinylu', 35000);
    BlindFake::knows($item, 'položka ceníku z přípravy testu; Bára by ji dohledala přes search_records');
    BlindFake::knows($this->room, 'místnost zákazníka z přípravy testu; porada ji čte ze složky');
    Turns::startAt(Outbound::at('2026-11-23 18:00'));
    BriefingTurns::start($this->company, 'evening');
    $model = FakeModel::swap([
        Reply::withToolCall(ChangePriceListItemPriceTool::NAME, ['price_list_item_id' => $item, 'unit_price' => 380], id: 'call_price'),
        Reply::withToolCall(WakeSubjectTool::NAME, ['subject_type' => 'room', 'subject_id' => $this->room], id: 'call_wake'),
        ReplyTurns::silent(),
    ]);

    BriefingTurns::run($this->company);

    expect(array_column(ReplyTurns::results($model), 1))->toBe([false, false])
        ->and(array_column(QuoteFollowUps::cards($this->company), 0))->toBe(['approval'])
        ->and($model->prompts())->toHaveCount(3)
        ->and(ReplyTurns::results($model)[1][0])->toStartWith(WakeSubjectTool::WOKEN);
});

dataset('nabídka přestane čekat', [
    'zákazník ji přijal' => [fn (object $test, string $quote) => QuoteFollowUps::answer($test->company, $test->job, $test->novak, $quote)],
    'zákazník ji odmítl' => [fn (object $test, string $quote) => QuoteFollowUps::answer($test->company, $test->job, $test->novak, $quote, decline: true)],
    'řemeslník ji stáhl' => [fn (object $test, string $quote) => expect(Quotes::run($test->company, new WithdrawQuote($quote, 2))->ok())->toBeTrue()],
    'řemeslník ji upravil a novou verzi neposlal' => [fn (object $test, string $quote) => QuoteFollowUps::unsentRevision($test->company, $quote)],
    'nová verze, jiná částka' => [fn (object $test, string $quote) => QuoteFollowUps::secondRevision($test->company, $test->job, $test->novak, $quote)],
    'nová verze, stejná částka a jiný odkaz' => [fn (object $test, string $quote) => QuoteFollowUps::secondRevision($test->company, $test->job, $test->novak, $quote, '20.000')],
]);

it('karta čeká a nabídka mezitím přestane čekat nebo dostane novou verzi: schválení dřív, než to log zpracuje, nic nepošle', function (Closure $meanwhile) {
    $quote = followUpWaitingCard($this);
    Outbound::at('2026-11-23 10:10');
    $meanwhile($this, $quote);

    expect(QuoteFollowUps::approve($this->company)->outcome)->toBe(SettlementOutcome::Failed)
        ->and(QuoteFollowUps::sent($this->company, $this->room))->toBe([]);
})->with('nabídka přestane čekat');

it('karta čeká a nabídka mezitím přestane čekat nebo dostane novou verzi: karta se stáhne sama a nic neodejde', function (Closure $meanwhile) {
    $quote = followUpWaitingCard($this);
    // Odeslání nabídky log zpracuje ještě před změnou, jinak by kartu stáhlo ono místo události, kterou případ zkouší.
    Turns::drainEvents();
    expect(QuoteFollowUps::card($this->company)->status)->toBe(ProposalStatus::Pending);
    Outbound::at('2026-11-23 10:10');
    $meanwhile($this, $quote);
    Turns::drainEvents();
    $card = QuoteFollowUps::card($this->company);

    expect($card->status)->toBe(ProposalStatus::Withdrawn)
        ->and($card->withdrawal['reason'] ?? null)->toBe('system')
        ->and(QuoteFollowUps::sent($this->company, $this->room))->toBe([]);
})->with('nabídka přestane čekat');

it('karta, jejíž připomenutí pořád platí, čeká dál: událost odeslání zpracovaná až po ní i změna jiné nabídky zákazníka', function () {
    followUpWaitingCard($this);
    $other = QuoteFollowUps::quote($this->company, Jobs::create($this->company, $this->novak, 'Dlažba'), $this->novak);
    Outbound::at('2026-11-23 10:10');
    expect(Quotes::run($this->company, new WithdrawQuote($other, 2))->ok())->toBeTrue();

    Turns::drainEvents();

    expect(QuoteFollowUps::card($this->company)->status)->toBe(ProposalStatus::Pending);
});

it('„zeptej se“ jen u jiného zákazníka: připomenutí odejde samo', function () {
    $other = People::create($this->company, 'Eva Malá', '+420602111222');
    Rules::id(Rules::agree($this->company, 'autonomy', 'person', $other, Rules::COMPOSED, ['level' => 'ask', 'area' => 'quote_follow_ups']));
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);

    QuoteFollowUps::thought($this->company, $this->job, $quote);

    expect(QuoteFollowUps::sent($this->company, $this->room))->toHaveCount(1);
});

// Zakladatel 17. 12. 2026: zákaz dohody zastaví i schválenou zprávu čekající ve frontě.
it('schválené „Ráno v …“ a řemeslník mezitím připomínání zakáže: ráno neodejde', function (string $topic) {
    $quote = QuoteFollowUps::quote($this->company, $this->job, $this->novak);
    QuoteFollowUps::agree($this->company, $this->agreed, ['quote_follow_ups' => 'ask']);
    QuoteFollowUps::thought($this->company, $this->job, $quote);
    Outbound::at('2026-11-23 23:00');
    QuoteFollowUps::approve($this->company, morning: true);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    Outbound::at('2026-11-23 23:10');
    Rules::id(Rules::agree($this->company, 'never_initiate', 'company', null, Rules::COMPOSED, ['forbids' => true, 'topic' => $topic]));
    Outbound::dispatch('2026-11-24 09:00');

    expect($queued->held_until)->not->toBeNull()
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Withdrawn);
})->with(['o připomínání nabídek' => ['quote_follow_ups'], 'o penězích' => ['money']]);

it('schválené „Ráno v …“ a řemeslník mezitím nabídku upraví a novou verzi nepošle: ráno neodejde', function () {
    $quote = followUpWaitingCard($this);
    Outbound::at('2026-11-23 23:00');
    QuoteFollowUps::approve($this->company, morning: true);
    [$queued] = QuoteFollowUps::sent($this->company, $this->room);
    Outbound::at('2026-11-23 23:10');
    QuoteFollowUps::unsentRevision($this->company, $quote);
    Outbound::dispatch('2026-11-24 09:00');

    expect($queued->held_until)->not->toBeNull()
        ->and(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->status_reason->toBe('quote_not_awaiting');
});
