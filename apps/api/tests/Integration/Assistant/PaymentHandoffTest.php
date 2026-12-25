<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Subjects\Conversation\WaitingProposals;
use App\Domain\Assistant\Tools\NoteFromCustomer\NoteFromCustomerTool;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyCustomerTool;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Question\Contents\Handoff\Payment\PaymentChoices;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceReminders;
use Tests\Support\Documents\Issuing;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Zákazník se ozval k úhradě nezaplacené faktury (#1522; zakladatel 22. 12. 2026: „Ano, jedna karta o platbě“, „Stejná
 * karta; u sporu připomínka stojí“): Bára to předá tvrzením `handoff` s tématem `payment` a řemeslník dostane jednu
 * kartu s volbami. Co zákazník napsal, kód nečte; věty v testech jsou jen data pro fake model.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zákazník má jednu nezaplacenou fakturu | jedna karta s volbami a fakturou (číslo, zbytek) |
 * | zákazník má dvě nezaplacené, nebo žádnou | karta s volbami bez faktury: kód nehádá |
 * | zákazník napíše k platbě znovu, karta čeká | druhá karta nevznikne |
 * | volby karty | „Zaplatil“, „Nezaplatil, připomeň“, „Zatím nepřipomínat“ a vlastní slova; zákazníkovi se volba nepředává |
 * | co z karty dostane Bára | zbytek faktury v korunách, žádné číslo v haléřích; ID dokladu zůstane |
 * | popis nástrojů | téma `payment` v `reply_customer`, poznámka pro paměť o úhradě faktury ne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    Outbound::at('2026-11-23 10:00');
    GrantedAreas::install(false);
    $this->company = Companies::create('Hájek podlahy');
    $this->tradesman = Proposals::tradesman($this->company);
    $this->job = DocumentDrafts::job($this->company);
    Issuing::bankAccount($this->company);
    $this->invoice = InvoiceReminders::issued($this->company, $this->job);
    $this->room = CreditNotes::room($this->company, $this->invoice);
    $this->phone = (string) CompanyContext::run($this->company->id, fn () => DB::table('person_identifiers')->where('type', 'phone')
        ->where('person_id', Outbound::roomPerson($this->company, $this->room))->value('value_normalized'));
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Zákazník napíše `$text` a Bára to předá jako platbu; vrátí obsahy čekajících předání. */
function paymentHandoffSaid(object $test, string $text): array
{
    Rooms::sms($test->company, $test->phone, $text);
    FakeModel::swap([ReplyTurns::call('Předám to.', [['kind' => 'handoff', 'topic_kind' => 'payment', 'requested_discount_bp' => null, 'quote_id' => null]])]);
    Turns::run($test->company, $test->room);

    return array_column(Turns::handoffs($test->company), 'payload');
}

it('zákazník s jednou nezaplacenou fakturou: jedna karta s volbami a fakturou, zákazník dostane jen šablonu předání', function () {
    $cards = paymentHandoffSaid($this, 'Už jsem to poslal.');
    $options = CompanyContext::run($this->company->id, fn () => array_column(app(QuestionType::class)->answerOptions(Proposal::query()->where('type', QuestionType::NAME)->firstOrFail())->choices, 'option'));

    expect($cards)->toHaveCount(1)
        ->and($cards[0])->toMatchArray(['topic_kind' => 'payment', 'customer_notified' => true])
        ->and($cards[0][PaymentChoices::FIELD]['invoice'])->toMatchArray(['document_id' => $this->invoice, 'outstanding' => InvoiceReminders::PAYABLE, 'currency' => 'CZK'])
        ->and($options)->toBe([PaymentChoices::PAID, PaymentChoices::REMIND, PaymentChoices::HOLD])
        ->and(array_column(Turns::outbound($this->company, $this->room), 'body'))->toBe([ReplyTurns::HANDOFF_TEXT])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('proposals')->count()))->toBe(1);
});

it('Bára dostane kartu o platbě se zbytkem faktury v korunách a s ID dokladu; bez faktury jde obsah beze změny', function (bool $invoice) {
    InvoiceReminders::question($this->company, $this->room, $invoice ? $this->invoice : null);

    $payload = CompanyContext::run($this->company->id, fn () => app(WaitingProposals::class)->of($this->tradesman, 'Europe/Prague'))['open_proposals'][0]['payload'];

    expect($payload[PaymentChoices::FIELD])->toBe(['invoice' => $invoice ? ['document_id' => $this->invoice, 'number' => '2026000001', 'outstanding' => '12 400 Kč'] : null])
        ->and(json_encode($payload, JSON_THROW_ON_ERROR))->not->toContain((string) InvoiceReminders::PAYABLE)
        ->and($payload['last_input_id'])->toBe(InvoiceReminders::QUESTION_INPUT);
})->with(['s fakturou' => true, 'bez faktury' => false]);

it('kód nehádá fakturu: se dvěma nezaplacenými nebo žádnou je karta bez faktury a volby zůstávají', function (Closure $given) {
    $given($this);

    $cards = paymentHandoffSaid($this, 'Už jsem to poslal.');

    expect($cards)->toHaveCount(1)
        ->and($cards[0][PaymentChoices::FIELD])->toBe(['invoice' => null]);
})->with([
    'dvě nezaplacené' => [fn (object $test) => InvoiceReminders::issued($test->company, $test->job)],
    'žádná nezaplacená' => [fn (object $test) => expect(CompanyActions::run($test->company, new RecordManualPayment($test->invoice), actor: Actor::tradesman($test->company->id, $test->tradesman))->ok())->toBeTrue()],
]);

it('zákazník napíše k platbě znovu, dokud karta čeká: druhá karta nevznikne', function () {
    paymentHandoffSaid($this, 'Už jsem to poslal.');

    $cards = paymentHandoffSaid($this, 'Fakt, v pondělí ráno.');

    expect($cards)->toHaveCount(1);
});

it('nástroje Báře řeknou, že úhrada nezaplacené faktury je téma payment, ne poznámka pro paměť', function () {
    $reply = app(ReplyCustomerTool::class)->definition()->parametersSchema;
    $note = app(NoteFromCustomerTool::class)->definition();

    expect($reply)->toContain('payment (zákazník mluví o úhradě faktury, kterou ještě nemá zaplacenou')
        ->and($reply)->toContain('o platbě dám vědět panu Hájkovi')
        ->and($note->description)->toContain('tvrzením handoff s tématem payment');
});
