<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Invoice\Outdated\OutdatedBalanceNotices;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\Quote\Outdated\OutdatedPriceNotices;
use App\Domain\Assistant\Tools\ReplyCustomer\Rechecks\LostSupport\LostSupportRecheck;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Events\PaymentReversed;
use App\Domain\Documents\Messages\Reminder\Outdated\OutdatedReminderNotices;
use App\Domain\Documents\Rechecks\PaymentQuestion\PaymentQuestionRecheck;
use App\Domain\Events\EventLog;
use App\Domain\People\Actions\SetContactRefusal;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Commands\ReversePayment\Returned\ReturnedInvoice;
use App\Domain\Proposals\Commands\ReversePayment\ReversePaymentCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\Contents\Handoff\Payment\PaymentChoices;
use App\Domain\Quotes\Actions\SendQuote;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Returned\ReturnedChanges;
use App\Domain\Rooms\Outbound\Tradesman\TradesmanMessages;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\InvoiceMessages;
use Tests\Support\Documents\InvoiceReminders;
use Tests\Support\Documents\Issuing;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;
use Tests\Support\QuoteFollowUps;
use Tests\Support\Quotes;
use Tests\Support\Rooms;

/*
 * Zpráva se zůstatkem faktury čeká na odeslání a zůstatek se mezitím změní (#2448). Zakladatel 25. 12. 2026: „Stejně jako
 * u nabídky (Doporučeno)“; vrácená změna: ADR 0050. Podklad je zůstatek uložený u tvrzení a dnešní stav úhrad, ne text. Faktura 2026000001 je na
 * 12 400 Kč, splatná 19. 11. 2026; řemeslník zprávu schválil v pondělí 23. 11. ve 22:30 na „Ráno v 8:00“.
 *
 * | Co se do rána stane | Zpráva | Řemeslník |
 * |---|---|---|
 * | nic, nebo platba, kterou hned stornoval | odejde | nic, ani otázka |
 * | platba (část, celá), dobropis | odpověď neodejde | jednou se dozví, že se zůstatek změnil |
 * | uhrazená faktura dostane ještě dobropis | odejde: „nic nezbývá“ platí dál | nic |
 * | odpověď nese i cenu nabídky a změní se jen jedno | neodejde | slyší jen o tom, co se změnilo |
 * | platba a ráno její storno | sama neodejde; po „ano“ odejde táž | Bára se jednou zeptá; když mu mezitím odpověděl sám, ne |
 * | dvě platby a storno jen jedné | neodejde | neptá se: částka pořád nesedí |
 * | připomínka: částečná platba nebo dobropis | neodejde | jednou se dozví, že neodešla a kolik zbývá |
 * | připomínka: celá zaplacená | neodejde | nic |
 * | připomínka: platba a ráno její storno | sama neodejde; po „ano“ odejde táž, po „ne“ ne | jednou se zeptá, ani po dalším stornu znovu |
 * | připomínka: po ní už jiná k téže faktuře odešla nebo čeká, pak storno | neodejde, ani po „ano“ na starší otázku | neptá se; na kartě uslyší proč |
 * | připomínka: zastavila ji platba, pak na otázku k platbě řekl „Zatím nepřipomínat“ a platbu stornoval | neodejde | neptá se |
 * | připomínka: platbu zapsala odpověď „Zaplatil“ na otázku k platbě a pak ji stornoval | sama neodejde; po „ano“ odejde táž | zeptá se stejně: jak platba vznikla, pravidlo nemění |
 * | připomínka: na otázku k platbě řekl „Zatím nepřipomínat“, pozdější platba a storno | neodejde | neptá se: nezastavila ji platba |
 * | připomínka, kterou Bára zahájila sama: platba a storno | neodejde | neptá se: neschválil ji; po „Nezaplatil, připomeň“ už ano |
 * | otázka čeká, přijde další platba nebo otázka k platbě a řemeslník řekne „ano“ | nový pokus nevznikne | karta řekne proč |
 * | otázka čeká, „Nezaplatil, připomeň“ pustí tutéž připomínku, ta odejde a pak řekne „ano“ | podruhé neodejde | uslyší proč |
 * | po „ano“ se zákazník ozve k platbě, než připomínka odejde | neodejde | rozhodne na nové otázce |
 * | storno platby na jiné faktuře; událost zpracovaná v cizí firmě | neodejde | neptá se |
 */

uses(CleanDatabase::class);

const QUEUED_BALANCE_SENTENCE = 'Faktura 2026000001 je na 12 400 Kč, splatná 19. listopadu.';

const QUEUED_BALANCE_CUSTOMER = ' (Jan Novák, +420 777 123 456)';

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

beforeEach(function () {
    Proposals::registerTestModules();
    Turns::registerTestModules();
    InvoiceMessages::realOutbound();
    Outbound::at('2026-11-05 10:00');
    $this->company = Companies::create('Hájek');
    $this->tradesman = Proposals::tradesman($this->company);
    $this->quote = Quotes::create($this->company);
    expect(Quotes::run($this->company, SendQuote::direct($this->quote, 1))->ok())->toBeTrue();
    Issuing::bankAccount($this->company);
    $this->invoice = InvoiceReminders::issued($this->company, Quotes::load($this->company, $this->quote)->job_id);
    $asked = Rooms::sms($this->company, '+420777123456', 'Dobrý den, kolik mám zaplatit?');
    [$this->room, $this->asked] = [(string) $asked->roomId, (string) $asked->messageId];
    InvoiceReminders::consume();

    // Řemeslník zapíše platbu; `null` = celý zbytek. Vrátí její ID.
    $this->pay = function (?int $amount = null): string {
        $paid = CompanyActions::run($this->company, new RecordManualPayment($this->invoice, $amount), actor: Actor::tradesman($this->company->id, $this->tradesman));
        expect($paid->ok())->toBeTrue((string) $paid->reason);

        return (string) $paid->data['payment_id'];
    };
    // Řemeslník na kartu odpoví a exekutor ji vyřídí.
    $this->answer = function (string $card, array $answer): void {
        expect(Proposals::answer($this->company, $this->tradesman, $card, $answer)->ok())->toBeTrue();
        InvoiceReminders::consume();
    };
    // Storno platby schválené na kartě; vrátí kartu.
    $this->reverse = function (string $payment): string {
        $card = Proposals::approval($this->company, $this->room, ['type' => ReversePaymentCommand::NAME, 'input' => ['payment_id' => $payment]], text: null);
        ($this->answer)($card, ['decision' => 'approve']);

        return $card;
    };
    // Otázky, jestli poslat zprávu, která kvůli platbě neodešla, od nejstarší.
    $this->offers = fn (): array => array_values(array_filter(Outbound::proposals($this->company), fn (Proposal $proposal): bool => ($proposal->payload['command']['type'] ?? null) === ResendMessageCommand::NAME));
    // Co Bára řekla o neodeslané zprávě: nad čím a s jakým textem.
    $this->notices = fn (): array => array_values(array_map(fn (Proposal $notice): array => [$notice->subject_type, $notice->subject_id, $notice->payload['text'] ?? null],
        array_filter(Outbound::proposals($this->company), fn (Proposal $proposal): bool => $proposal->type === NoticeType::NAME && str_contains((string) ($proposal->payload['text'] ?? ''), 'neodešla'))));
    // Ráno v 8:00: stav a důvod zprávy po převzetí.
    $this->morning = function (RoomMessage $queued): array {
        Outbound::dispatch('2026-11-24 08:00');
        InvoiceReminders::consume();
        $message = Outbound::message($this->company, $queued->id);

        return [$message->status, $message->status_reason];
    };
});

/** Řemeslník ve 22:30 schválí na „Ráno v 8:00“ odpověď s fakturou, na které zbývá `$outstanding`; vrátí ji ve frontě, je 23:00. */
function queuedBalance(object $test, string $sentence = QUEUED_BALANCE_SENTENCE, ?string $outstanding = '12 400 Kč', bool $withQuote = false, ?string $withInvoice = null): RoomMessage
{
    FixedTurnOrigins::allow(InitiatedBy::Reply);
    Outbound::at('2026-11-23 22:30');
    $invoice = ['kind' => 'invoice', 'invoice_id' => $test->invoice, 'stated' => ['outstanding' => $outstanding]];
    $quote = ['kind' => 'quote', 'quote_id' => $test->quote, 'stated' => ['total' => '7 000 Kč', 'valid_until' => '2026-12-05']];
    $reply = $withQuote
        ? ['text' => "{$sentence} Nabídka vychází na 7 000 Kč s platností do 5. prosince.", 'draft' => '{claim:1} Nabídka vychází na {claim:2}.', 'claims' => [$invoice, $quote]]
        : ['text' => $sentence, 'draft' => '{claim:1}', 'claims' => [$invoice]];
    if ($withInvoice !== null) {
        $reply = ['text' => "{$sentence} Faktura 2026000002 je na 12 400 Kč, splatná 19. listopadu.", 'draft' => '{claim:1} {claim:2}', 'claims' => [$invoice, [...$invoice, 'invoice_id' => $withInvoice]]];
    }
    $card = Proposals::approval($test->company, $test->room, ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply_to_input_id' => $test->asked, 'reply' => $reply]]);
    ($test->answer)($card, ['decision' => 'approve', 'morning' => true]);

    return queuedBalanceWaiting($test);
}

/** Zákazník se v noci ozval k platbě a řemeslník na „Nezaplatil, připomeň“ schválil připomínku na ráno; vrátí ji ve frontě, je 23:00. */
function queuedBalanceReminder(object $test): RoomMessage
{
    Outbound::at('2026-11-23 22:20');
    $question = InvoiceReminders::question($test->company, $test->room, $test->invoice);
    InvoiceReminders::consume();
    Outbound::at('2026-11-23 22:30');
    ($test->answer)($question, ['option' => PaymentChoices::REMIND]);
    $card = CompanyContext::run($test->company->id, fn (): string => Proposal::query()->where('follows_id', $question)->sole()->id);
    ($test->answer)($card, ['decision' => 'approve', 'morning' => true]);

    return queuedBalanceWaiting($test);
}

/** Co Bára řekne po odpovědi na kartu. */
function queuedBalanceSpoken(object $test, string $card): ?string
{
    return CompanyContext::run($test->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($card)));
}

function queuedBalanceWaiting(object $test): RoomMessage
{
    $messages = Outbound::outgoing($test->company, $test->room);
    expect($messages)->toHaveCount(1)->and($messages[0]->status)->toBe(OutboundStatus::Queued);
    Outbound::at('2026-11-23 23:00');

    return $messages[0];
}

it('zůstatek ráno pořád platí: schválená odpověď odejde a řemeslníkovi se nic neříká', function (Closure $overnight) {
    $queued = queuedBalance($this);
    $overnight($this);

    expect(($this->morning)($queued))->toBe([OutboundStatus::Sent, null])
        ->and(($this->notices)())->toBe([])
        ->and(($this->offers)())->toBe([]);
})->with([
    'nic se nestalo' => [fn (object $test) => null],
    'platba, kterou v noci zase stornoval' => [fn (object $test) => ($test->reverse)(($test->pay)())],
]);

it('zůstatek se změnil: ráno neodejde a Bára to řemeslníkovi řekne u zákazníka jednou', function (Closure $overnight) {
    $queued = queuedBalance($this);
    $overnight($this);

    expect(($this->morning)($queued))->toBe([OutboundStatus::Withdrawn, LostSupportRecheck::NAME])
        ->and(($this->notices)())->toBe($told = [['room', $this->room, sprintf(OutdatedBalanceNotices::CHANGED, '2026000001', '')]])
        ->and(Outbound::outgoing($this->company, $this->room))->toHaveCount(1);

    // Konzument tutéž událost zpracuje znovu, jako po pádu před posunem.
    CompanyContext::run($this->company->id, function () use ($queued) {
        $id = DB::table('domain_events')->where('type', 'room.message_status_changed')->where('aggregate_id', $queued->id)->orderByDesc('seq')->value('id');
        app(OutdatedBalanceNotices::class)->handle(app(EventLog::class)->findById((string) $id) ?? throw new LogicException('Stažení v logu není.'));
    });
    expect(($this->notices)())->toBe($told);
})->with([
    'část zaplacená' => [fn (object $test) => ($test->pay)(500000)],
    'celá zaplacená' => [fn (object $test) => ($test->pay)()],
    'dobropis na část' => [fn (object $test) => expect(CreditNotes::issue($test->company, $test->invoice, [CreditNotes::amount(1, 200000)], -200000)->ok())->toBeTrue()],
]);

it('odpověď se dvěma fakturami: řemeslník slyší čísla těch, na kterých se zůstatek změnil', function (bool $both, string $text) {
    $other = InvoiceReminders::issued($this->company, Quotes::load($this->company, $this->quote)->job_id);
    $queued = queuedBalance($this, withInvoice: $other);
    ($this->pay)(500000);
    if ($both) {
        expect(CompanyActions::run($this->company, new RecordManualPayment($other, 500000), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    }

    expect(($this->morning)($queued))->toBe([OutboundStatus::Withdrawn, LostSupportRecheck::NAME])
        ->and(($this->notices)())->toBe([['room', $this->room, $text]]);
})->with([
    'na jedné' => [false, 'Na faktuře 2026000001 se mezitím změnilo, kolik zbývá zaplatit, tak zákazníkovi zpráva s původní částkou neodešla. Napiš mi, co mu mám říct.'],
    'na obou' => [true, 'Na fakturách 2026000001 a 2026000002 se mezitím změnilo, kolik zbývá zaplatit, tak zákazníkovi zpráva s původní částkou neodešla. Napiš mi, co mu mám říct.'],
]);

// Review kolo 1, L1: který údaj zprávu zastavil, se už neví, ale zpráva neodešla a řemeslník to má slyšet.
it('odpověď zastavená platbou, kterou stornoval dřív, než se zastavení zpracovalo: Bára řekne, že neodešla, a zeptá se', function () {
    $queued = queuedBalance($this);
    $payment = ($this->pay)(500000);
    Outbound::dispatch('2026-11-24 08:00');
    expect(CompanyActions::run($this->company, new ReversePayment($payment), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    InvoiceReminders::consume();

    expect(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Withdrawn)
        ->and(($this->notices)())->toBe([['room', $this->room, sprintf(OutdatedBalanceNotices::CHANGED, '2026000001', '')]])
        ->and(($this->offers)())->toHaveCount(1);
});

it('uhrazená faktura s dalším dobropisem: „doplatit už nic nezbývá“ platí dál a odejde', function () {
    ($this->pay)();
    $queued = queuedBalance($this, 'Faktura 2026000001 je na 12 400 Kč, splatná 19. listopadu; doplatit už nic nezbývá.', null);
    expect(CreditNotes::issue($this->company, $this->invoice, [CreditNotes::amount(1, 200000)], -200000)->ok())->toBeTrue();

    expect(($this->morning)($queued))->toBe([OutboundStatus::Sent, null]);
});

it('odpověď s fakturou i nabídkou: řemeslník slyší jen o tom, co se změnilo', function (Closure $overnight, string $text) {
    $queued = queuedBalance($this, withQuote: true);
    $overnight($this);

    expect(($this->morning)($queued))->toBe([OutboundStatus::Withdrawn, LostSupportRecheck::NAME])
        ->and(($this->notices)())->toBe([['room', $this->room, $text]]);
})->with([
    'zapsaná platba' => [fn (object $test) => ($test->pay)(), sprintf(OutdatedBalanceNotices::CHANGED, '2026000001', '')],
    'upravená nabídka' => [fn (object $test) => QuoteFollowUps::unsentRevision($test->company, $test->quote), sprintf(OutdatedPriceNotices::CHANGED, '')],
]);

it('odpověď z tahu si pamatuje, jaký zůstatek řekla: po platbě neodejde, beze změny ano', function (bool $paid, OutboundStatus $status, ?string $reason) {
    Turns::startAt(Outbound::at('2026-11-23 22:20'));
    BlindFake::knows($this->invoice, 'doklad z přípravy testu; v rozhovoru je z get_job_details');
    FakeModel::swap([ReplyTurns::call('Dobrý den. {claim:1}', [['kind' => 'invoice', 'invoice_id' => $this->invoice]]), ReplyTurns::checkPasses()]);
    Turns::run($this->company, $this->room);
    // „Ověřím a ozvu se“ odejde hned, ať o oznámení AI ráno nečeká schválená odpověď.
    Outbound::dispatch('2026-11-23 22:25');
    $card = CompanyContext::run($this->company->id, fn (): string => Proposal::query()->where('type', ApprovalType::NAME)->where('payload->command->type', 'customer_reply')->sole()->id);
    ($this->answer)($card, ['decision' => 'approve', 'morning' => true]);
    [$queued] = array_values(array_filter(Outbound::outgoing($this->company, $this->room), fn (RoomMessage $message): bool => str_contains((string) $message->body, QUEUED_BALANCE_SENTENCE)));
    if ($paid) {
        ($this->pay)(500000);
    }

    expect(($this->morning)($queued))->toBe([$status, $reason]);
})->with([
    'v noci zapsaná platba' => [true, OutboundStatus::Withdrawn, LostSupportRecheck::NAME],
    'beze změny' => [false, OutboundStatus::Sent, null],
]);

it('platba stornovaná až ráno: Bára se zeptá, jestli odpověď poslat, sama ji nepošle a po „ano“ odejde tatáž', function () {
    $queued = queuedBalance($this);
    $payment = ($this->pay)();
    ($this->morning)($queued);

    $card = ($this->reverse)($payment);
    Outbound::dispatch('2026-11-24 08:05');
    $offers = ($this->offers)();

    expect($offers)->toHaveCount(1)
        ->and([$offers[0]->subject_id, $offers[0]->follows_id, $offers[0]->requires_signature])->toBe([$this->room, $card, false])
        ->and($offers[0]->payload['text'])->toBe(sprintf(ReturnedInvoice::REPLY, '2026000001', '12 400 Kč', QUEUED_BALANCE_CUSTOMER, QUEUED_BALANCE_SENTENCE))
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Withdrawn);

    ($this->answer)($offers[0]->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 08:10');

    expect(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::outgoing($this->company, $this->room))->toHaveCount(1);
});

it('po stornu se Bára neptá, když zákazníkovi mezitím odpověděl řemeslník nebo částka pořád nesedí', function (Closure $meanwhile) {
    $queued = queuedBalance($this);
    $payment = ($this->pay)(500000);
    $meanwhile($this, false);
    ($this->morning)($queued);
    $meanwhile($this, true);

    ($this->reverse)($payment);

    expect(($this->offers)())->toBe([]);
})->with([
    'odpověděl sám' => [fn (object $test, bool $stopped) => $stopped
        ? expect(app(TradesmanMessages::class)->write(Outbound::tradesman($test->company), $test->room, 'Zbývá 12 400 Kč.', null, 'test:own')->ok())->toBeTrue() : null],
    'jiná platba platí dál' => [fn (object $test, bool $stopped) => $stopped ? null : ($test->pay)(100000)],
]);

// Změnu vrací storno. Nově zapsaná platba je nová skutečnost, i když částka zase vyjde.
it('odpověď „doplatit už nic nezbývá“ zastavená stornem: po nové platbě se Bára neptá', function () {
    $payment = ($this->pay)();
    $queued = queuedBalance($this, 'Faktura 2026000001 je na 12 400 Kč, splatná 19. listopadu; doplatit už nic nezbývá.', null);
    ($this->reverse)($payment);
    $stopped = ($this->morning)($queued);

    ($this->pay)();
    InvoiceReminders::consume();

    expect($stopped)->toBe([OutboundStatus::Withdrawn, LostSupportRecheck::NAME])
        ->and(($this->offers)())->toBe([]);
});

it('připomínka stažená omylem zapsanou platbou: po stornu se Bára jednou zeptá, sama ji nepošle a rozhodne řemeslník', function (string $decision, OutboundStatus $status) {
    $queued = queuedBalanceReminder($this);
    $payment = ($this->pay)();
    $stopped = ($this->morning)($queued);

    $card = ($this->reverse)($payment);
    Outbound::dispatch('2026-11-24 09:05');
    $offers = ($this->offers)();
    $spoken = queuedBalanceSpoken($this, $card);

    expect($stopped)->toBe([OutboundStatus::Withdrawn, 'invoice_not_open'])
        ->and($offers)->toHaveCount(1)
        ->and($offers[0]->payload['text'])->toBe('Na faktuře 2026000001 zase zbývá zaplatit 12 400 Kč, ale připomínku zákazník'.QUEUED_BALANCE_CUSTOMER.' nedostal. Mám mu ji poslat?')
        ->and($spoken)->toEndWith('je znovu k úhradě, zbývá zaplatit 12 400 Kč. '.ReturnedInvoice::NOTE)
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Withdrawn);

    ($this->answer)($offers[0]->id, ['decision' => $decision]);
    Outbound::dispatch('2026-11-24 09:10');
    $sent = Outbound::message($this->company, $queued->id);
    $again = ($this->reverse)(($this->pay)());

    expect($sent->status)->toBe($status)
        // Otázka už nečeká, tak o ní Bára po dalším stornu nemluví.
        ->and(queuedBalanceSpoken($this, $again))->toEndWith('je znovu k úhradě, zbývá zaplatit 12 400 Kč.')
        ->and($sent->body)->toEndWith($queued->body)
        ->and(($this->offers)())->toHaveCount(1);
})->with([
    'po „ano“ odejde' => ['approve', OutboundStatus::Sent],
    'po „ne“ ne a znovu se neptá' => ['decline', OutboundStatus::Withdrawn],
]);

it('platbu zapsala odpověď „Zaplatil“ na otázku k platbě: po jejím stornu se Bára na připomínku zeptá stejně a po „ano“ odejde', function (bool $answeredFirst, string $reason, bool $askedTwice = false) {
    $queued = queuedBalanceReminder($this);
    Outbound::at('2026-11-23 23:10');
    $question = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    InvoiceReminders::consume();
    if ($askedTwice) {
        Outbound::at('2026-11-23 23:20');
        InvoiceReminders::question($this->company, $this->room, $this->invoice);
        InvoiceReminders::consume();
    }
    if ($answeredFirst) {
        ($this->answer)($question, ['option' => PaymentChoices::PAID]);
    }
    $stopped = ($this->morning)($queued);
    if (! $answeredFirst) {
        Outbound::at('2026-11-24 08:30');
        ($this->answer)($question, ['option' => PaymentChoices::PAID]);
    }
    $payment = CompanyContext::run($this->company->id, fn (): string => (string) DB::table('payments')->whereNull('reversed_at')->sole()->id);

    ($this->reverse)($payment);
    $offers = ($this->offers)();

    expect($stopped)->toBe([OutboundStatus::Withdrawn, $reason])
        ->and(InvoiceReminders::outstanding($this->company, $this->invoice))->toBe(InvoiceReminders::PAYABLE)
        ->and($offers)->toHaveCount(1)
        ->and($offers[0]->payload['text'])->toBe(sprintf(ReturnedInvoice::REMINDER, '2026000001', '12 400 Kč', QUEUED_BALANCE_CUSTOMER))
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Withdrawn);

    ($this->answer)($offers[0]->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:10');

    expect(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::outgoing($this->company, $this->room))->toHaveCount(1);
})->with([
    'odpověděl večer, ráno ji zastavila zapsaná úhrada' => [true, 'invoice_not_open'],
    'odpověděl až ráno, zastavila ji čekající otázka' => [false, PaymentQuestionRecheck::NAME],
    'vedle ní čekala novější otázka, kterou zapsaná úhrada stáhla' => [false, PaymentQuestionRecheck::NAME, true],
]);

it('připomínku zastavenou otázkou k platbě storno nenabídne, když poslední slovo řemeslníka nebylo „Zaplatil“ o téhle faktuře', function (array $options, bool $aboutOther = false) {
    $other = $aboutOther ? InvoiceReminders::issued($this->company, Quotes::load($this->company, $this->quote)->job_id) : null;
    $queued = queuedBalanceReminder($this);
    $ask = function () use ($other): string {
        $question = InvoiceReminders::question($this->company, $this->room, $other ?? $this->invoice);
        InvoiceReminders::consume();

        return $question;
    };
    Outbound::at('2026-11-23 23:10');
    $question = $ask();
    $stopped = ($this->morning)($queued);
    foreach ($options as $order => $option) {
        Outbound::at("2026-11-24 08:3{$order}");
        $question = $order === 0 ? $question : $ask();
        if ($option !== null) {
            ($this->answer)($question, ['option' => $option]);
        }
    }
    $payments = CompanyContext::run($this->company->id, fn (): array => DB::table('payments')->join('payment_allocations', 'payment_id', '=', 'payments.id')->where('document_id', $this->invoice)->pluck('payments.id')->all());

    ($this->reverse)($payments === [] ? ($this->pay)() : (string) $payments[0]);

    expect($stopped)->toBe([OutboundStatus::Withdrawn, PaymentQuestionRecheck::NAME])
        ->and(InvoiceReminders::outstanding($this->company, $this->invoice))->toBe(InvoiceReminders::PAYABLE)
        ->and(($this->offers)())->toBe([])
        ->and(Outbound::message($this->company, $queued->id)->status)->toBe(OutboundStatus::Withdrawn);
})->with([
    'Zatím nepřipomínat' => [[PaymentChoices::HOLD]],
    'otázka čeká' => [[null]],
    'Zaplatil a na další otázku Zatím nepřipomínat' => [[PaymentChoices::PAID, PaymentChoices::HOLD]],
    'Zaplatil a další otázka čeká' => [[PaymentChoices::PAID, null]],
    'Zaplatil u jiné faktury' => [[PaymentChoices::PAID], true],
]);

// Zakladatel 26. 12. 2026: „Říct u částečné platby (Doporučeno)“; když je zaplaceno celé, mlčí.
it('připomínka zastavená změnou zůstatku: řemeslník se jednou dozví, že neodešla a kolik zbývá; o zaplacené faktuře nic', function (Closure $overnight, ?string $rest) {
    $queued = queuedBalanceReminder($this);
    $overnight($this);
    $stopped = ($this->morning)($queued);
    $told = ($this->notices)();
    if ($rest !== null) {
        // Další platba po zastavení: táž zpráva už se nezastaví, a proto se nic neopakuje, ani když se událost zpracuje znovu.
        ($this->pay)(100000);
        InvoiceReminders::consume();
        CompanyContext::run($this->company->id, function () use ($queued) {
            $id = DB::table('domain_events')->where('type', 'room.message_status_changed')->where('aggregate_id', $queued->id)->orderByDesc('seq')->value('id');
            app(OutdatedReminderNotices::class)->handle(app(EventLog::class)->findById((string) $id) ?? throw new LogicException('Stažení v logu není.'));
        });
    }

    expect($stopped)->toBe([OutboundStatus::Withdrawn, 'invoice_not_open'])
        ->and($told)->toBe($rest === null ? [] : [['room', $this->room, "Na faktuře 2026000001 se mezitím změnilo, kolik zbývá zaplatit, tak zákazníkovi připomínka s původní částkou neodešla. Teď zbývá {$rest}. Mám mu připomenout zbytek?"]])
        ->and(($this->notices)())->toBe($told);
})->with([
    'částečná platba' => [fn (object $test) => ($test->pay)(500000), '7 400 Kč'],
    'dvě částečné platby' => [function (object $test): void {
        ($test->pay)(500000);
        ($test->pay)(200000);
    }, '5 400 Kč'],
    'dobropis na část' => [fn (object $test) => expect(CreditNotes::issue($test->company, $test->invoice, [CreditNotes::amount(1, 200000)], -200000)->ok())->toBeTrue(), '10 400 Kč'],
    'celá zaplacená' => [fn (object $test) => ($test->pay)(), null],
    'celá zaplacená nadvakrát' => [function (object $test): void {
        ($test->pay)(500000);
        ($test->pay)();
    }, null],
]);

it('částečná platba a připomínka: řekne to jen o schválené, kterou zastavil zůstatek, a dokud stará částka neplatí', function (string $case, int $told) {
    $own = in_array($case, ['neschválená', 'neschválená, kterou pustil odpovědí na kartě'], true);
    $queued = $own
        ? Outbound::message($this->company, InvoiceReminders::queued($this->company, Quotes::load($this->company, $this->quote)->job_id, $this->invoice, $this->room))
        : queuedBalanceReminder($this);
    $answer = function (): void {
        $question = InvoiceReminders::question($this->company, $this->room, $this->invoice);
        InvoiceReminders::consume();
        ($this->answer)($question, ['option' => PaymentChoices::REMIND]);
    };
    if ($case === 'neschválená, kterou pustil odpovědí na kartě') {
        $answer();
    }
    $payment = ($this->pay)(500000);
    if ($case === 'nahradila ji karta') {
        $answer();
    }
    if ($case === 'zákazník řekl „nepište mi“') {
        $customer = CompanyContext::run($this->company->id, fn () => RoomCustomer::of($this->room));
        expect(CompanyActions::run($this->company, new SetContactRefusal($customer, true))->ok())->toBeTrue();
    }
    Outbound::dispatch('2026-11-24 08:00');
    if ($case === 'platbu mezitím stornoval') {
        expect(CompanyActions::run($this->company, new ReversePayment($payment), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    }
    InvoiceReminders::consume();

    expect(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)
        ->status_reason->toBe($case === 'zákazník řekl „nepište mi“' ? ClaimMessage::CONTACT_REFUSED : 'invoice_not_open')
        ->and(($this->notices)())->toHaveCount($told)
        ->and(($this->offers)())->toHaveCount($case === 'platbu mezitím stornoval' ? 1 : 0);
})->with([
    ['neschválená', 0],
    ['neschválená, kterou pustil odpovědí na kartě', 1],
    ['nahradila ji karta', 0],
    ['zákazník řekl „nepište mi“', 0],
    ['platbu mezitím stornoval', 0],
]);

/** Zákazník se znovu ozve k platbě a řemeslník na „Nezaplatil, připomeň“ schválí další připomínku; vrátí její kartu. */
function queuedBalanceAnotherReminder(object $test): string
{
    Outbound::at('2026-11-24 08:30');
    $question = InvoiceReminders::question($test->company, $test->room, $test->invoice);
    InvoiceReminders::consume();
    Outbound::at('2026-11-24 08:35');
    ($test->answer)($question, ['option' => PaymentChoices::REMIND]);
    $card = CompanyContext::run($test->company->id, fn (): string => Proposal::query()->where('follows_id', $question)->sole()->id);
    ($test->answer)($card, ['decision' => 'approve']);

    return $card;
}

it('zastavenou připomínku po stornu nenabídne, když po ní jiná k téže faktuře odešla nebo čeká', function (?OutboundStatus $other, int $offers) {
    $queued = queuedBalanceReminder($this);
    $payment = ($this->pay)(500000);
    ($this->morning)($queued);
    $card = queuedBalanceAnotherReminder($this);
    if ($other === OutboundStatus::Sent) {
        Outbound::dispatch('2026-11-24 09:00');
    }
    if ($other === OutboundStatus::Withdrawn) {
        ($this->pay)(100000);
        Outbound::dispatch('2026-11-24 09:00');
        InvoiceReminders::consume();
        $later = CompanyContext::run($this->company->id, fn (): string => (string) DB::table('payments')->where('id', '!=', $payment)->sole()->id);
        expect(CompanyActions::run($this->company, new ReversePayment($later), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    }
    $second = CompanyContext::run($this->company->id, fn () => RoomMessage::query()->where('proposal_id', $card)->sole());

    ($this->reverse)($payment);

    expect($second->status)->toBe($other)
        ->and($second->body)->toContain('7 400 Kč')
        ->and(array_filter(($this->offers)(), fn (Proposal $offer): bool => $offer->payload['command']['input']['message_id'] === $queued->id))->toHaveCount($offers);
})->with([
    'odešla' => [OutboundStatus::Sent, 0],
    'čeká na odeslání' => [OutboundStatus::Queued, 0],
    'sama se zastavila, zákazník ji nemá' => [OutboundStatus::Withdrawn, 1],
]);

it('otázka čeká a mezitím odejde jiná připomínka: po „ano“ stará neodejde a karta řekne proč', function () {
    $queued = queuedBalanceReminder($this);
    $payment = ($this->pay)(500000);
    ($this->morning)($queued);
    ($this->reverse)($payment);
    [$offer] = ($this->offers)();
    queuedBalanceAnotherReminder($this);
    Outbound::dispatch('2026-11-24 09:00');

    ($this->answer)($offer->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:10');

    expect(queuedBalanceSpoken($this, $offer->id))->toBe('Schváleno, ale nešlo to: Neodešla, protože k téže faktuře mezitím odešla nebo čeká na odeslání jiná připomínka.')
        ->and(array_map(fn (RoomMessage $message): ?OutboundStatus => $message->status, Outbound::outgoing($this->company, $this->room)))->toBe([OutboundStatus::Withdrawn, OutboundStatus::Sent]);
});

// Znění zakladatel 27. 12. 2026: „Znění v první osobě“. Čte ho model a Bára ho řemeslníkovi převypráví.
it('otázka čeká a „Nezaplatil, připomeň“ mezitím pustí tutéž připomínku: po „ano“ podruhé neodejde a důvod je v první osobě', function () {
    $queued = queuedBalanceReminder($this);
    Outbound::at('2026-11-23 23:10');
    $question = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    InvoiceReminders::consume();
    ($this->morning)($queued);
    Outbound::at('2026-11-24 08:30');
    ($this->answer)($question, ['option' => PaymentChoices::PAID]);
    ($this->reverse)(CompanyContext::run($this->company->id, fn (): string => (string) DB::table('payments')->whereNull('reversed_at')->sole()->id));
    [$offer] = ($this->offers)();
    Outbound::at('2026-11-24 08:40');
    $again = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    InvoiceReminders::consume();
    Outbound::at('2026-11-24 08:45');
    ($this->answer)($again, ['option' => PaymentChoices::REMIND]);
    Outbound::dispatch('2026-11-24 09:00');
    $sent = Outbound::message($this->company, $queued->id);

    ($this->answer)($offer->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:10');

    expect($sent->status)->toBe(OutboundStatus::Sent)
        ->and(queuedBalanceSpoken($this, $offer->id))->toBe('Schváleno, ale nešlo to: Znovu jde poslat jen zprávu, o které nevím, jestli došla, nebo kterou jsem stáhla s otázkou na tebe.')
        ->and(Outbound::outgoing($this->company, $this->room))->toHaveCount(1)
        ->and(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Sent)->attempt->toBe($sent->attempt);
});

it('připomínku zastavila platba: po stornu rozhoduje, co řemeslník naposled řekl na otázku k platbě téhle faktury', function (array $options, int $offers) {
    $other = InvoiceReminders::issued($this->company, Quotes::load($this->company, $this->quote)->job_id);
    if ($options === ['dřív']) {
        Outbound::at('2026-11-23 22:10');
        $question = InvoiceReminders::question($this->company, $this->room, $this->invoice);
        InvoiceReminders::consume();
        ($this->answer)($question, ['option' => PaymentChoices::HOLD]);
    }
    $queued = queuedBalanceReminder($this);
    $payment = ($this->pay)(500000);
    $stopped = ($this->morning)($queued);
    foreach ($options === ['dřív'] ? [] : $options as $order => $option) {
        Outbound::at("2026-11-24 08:3{$order}");
        $question = InvoiceReminders::question($this->company, $this->room, $option === 'jiná faktura' ? $other : $this->invoice);
        InvoiceReminders::consume();
        ($this->answer)($question, ['option' => $option === 'jiná faktura' ? PaymentChoices::HOLD : $option]);
    }

    ($this->reverse)($payment);

    expect($stopped)->toBe([OutboundStatus::Withdrawn, 'invoice_not_open'])
        ->and(($this->offers)())->toHaveCount($offers);
})->with([
    'Zatím nepřipomínat' => [[PaymentChoices::HOLD], 0],
    'Zatím nepřipomínat a pak Nezaplatil, připomeň' => [[PaymentChoices::HOLD, PaymentChoices::REMIND], 1],
    'Zatím nepřipomínat u jiné faktury' => [['jiná faktura'], 1],
    'Zatím nepřipomínat dřív, než připomínku schválil' => [['dřív'], 1],
]);

// ADR 0050: pravidlo platí pro schválenou zprávu. Souhlas je i „Nezaplatil, připomeň“, kterým řemeslník čekající připomínku pustil.
it('připomínka, kterou Bára zahájila sama: po stornu se na ni ptá, jen když ji řemeslník mezitím pustil odpovědí na kartě', function (bool $released) {
    $id = InvoiceReminders::queued($this->company, Quotes::load($this->company, $this->quote)->job_id, $this->invoice, $this->room);
    $queued = Outbound::message($this->company, $id);
    if ($released) {
        $question = InvoiceReminders::question($this->company, $this->room, $this->invoice);
        InvoiceReminders::consume();
        Outbound::at('2026-11-23 22:30');
        ($this->answer)($question, ['option' => PaymentChoices::REMIND]);
    }
    $payment = ($this->pay)();
    $stopped = ($this->morning)($queued);

    ($this->reverse)($payment);

    expect($queued->proposal_id)->toBeNull()
        ->and($stopped)->toBe([OutboundStatus::Withdrawn, 'invoice_not_open'])
        ->and(array_map(fn (Proposal $offer): string => $offer->payload['command']['input']['message_id'], ($this->offers)()))->toBe($released ? [$id] : []);
})->with(['neschválená' => [false], '„Nezaplatil, připomeň“' => [true]]);

it('připomínka není odpověď na dotaz: ptá se, i když řemeslník zákazníkovi mezitím něco napsal', function () {
    $queued = queuedBalanceReminder($this);
    $payment = ($this->pay)();
    ($this->morning)($queued);
    expect(app(TradesmanMessages::class)->write(Outbound::tradesman($this->company), $this->room, 'Ozvu se zítra.', null, 'test:own')->ok())->toBeTrue();

    ($this->reverse)($payment);

    expect($queued->reply_to_id)->not->toBeNull()
        ->and(($this->offers)())->toHaveCount(1);
});

it('otázka, která už neplatí: po „ano“ nový pokus nevznikne a karta řekne proč', function (Closure $prepare, Closure $meanwhile, string $why) {
    $queued = $prepare($this);
    $payment = ($this->pay)();
    ($this->morning)($queued);
    ($this->reverse)($payment);
    [$offer] = ($this->offers)();
    $meanwhile($this);

    ($this->answer)($offer->id, ['decision' => 'approve']);

    expect(queuedBalanceSpoken($this, $offer->id))->toBe('Schváleno, ale nešlo to: '.$why)
        ->and(Outbound::message($this->company, $queued->id))->status->toBe(OutboundStatus::Withdrawn)->attempt->toBe($queued->attempt);
})->with([
    'připomínka, přišla další platba' => [fn (object $test) => queuedBalanceReminder($test), fn (object $test) => ($test->pay)(500000), 'Neodešla, protože to, co říká, mezitím přestalo platit.'],
    'odpověď, přišla další platba' => [fn (object $test) => queuedBalance($test), fn (object $test) => ($test->pay)(500000), 'Neodešla, protože údaj v ní mezitím přestal platit, třeba cena nabídky, kterou řemeslník změnil, nebo kolik zbývá zaplatit na faktuře.'],
]);

// Celá cesta `HoldsAgain` (review #2447 kolo 2, L2): nový pokus projde, ale otázku, která přišla až po souhlasu, přeověření ctí.
it('připomínka po odpovědi „Zaplatil“, jejím stornu a „ano“: zastaví ji jen nová otázka k platbě nebo platba', function (string $when) {
    $queued = queuedBalanceReminder($this);
    Outbound::at('2026-11-23 23:10');
    $question = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    InvoiceReminders::consume();
    ($this->morning)($queued);
    Outbound::at('2026-11-24 08:30');
    ($this->answer)($question, ['option' => PaymentChoices::PAID]);
    ($this->reverse)(CompanyContext::run($this->company->id, fn (): string => (string) DB::table('payments')->whereNull('reversed_at')->sole()->id));
    [$offer] = ($this->offers)();
    $ask = function (): void {
        InvoiceReminders::question($this->company, $this->room, $this->invoice);
        InvoiceReminders::consume();
    };

    Outbound::at('2026-11-24 09:00');
    if ($when === 'před „ano“') {
        $ask();
    }
    if ($when === 'platba před „ano“') {
        ($this->pay)(500000);
    }
    ($this->answer)($offer->id, ['decision' => 'approve']);
    $requeued = Outbound::message($this->company, $queued->id);
    if ($when === 'po „ano“') {
        Outbound::at('2026-11-24 09:00:02');
        $ask();
    }
    Outbound::dispatch('2026-11-24 09:10');
    $message = Outbound::message($this->company, $queued->id);

    expect($requeued->status)->toBe(str_ends_with($when, 'před „ano“') ? OutboundStatus::Withdrawn : OutboundStatus::Queued)
        ->and([$message->status, $message->status_reason])->toBe($when === 'žádná' ? [OutboundStatus::Sent, null] : [OutboundStatus::Withdrawn, PaymentQuestionRecheck::NAME]);
    if (str_ends_with($when, 'před „ano“')) {
        // Karta říká, co připomínku drží teď, ne co ji zastavilo tehdy (review kolo 1, L3).
        expect(queuedBalanceSpoken($this, $offer->id))->toBe('Schváleno, ale nešlo to: '.($when === 'před „ano“'
            ? 'Neodešla, protože se zákazník mezitím ozval k platbě a rozhodoval o tom řemeslník.'
            : 'Neodešla, protože to, co říká, mezitím přestalo platit.'));
    }
})->with(['žádná', 'před „ano“', 'platba před „ano“', 'po „ano“']);

it('storno platby na jiné faktuře se zastavené zprávy netýká', function () {
    $other = InvoiceReminders::issued($this->company, Quotes::load($this->company, $this->quote)->job_id);
    $queued = queuedBalanceReminder($this);
    $paid = CompanyActions::run($this->company, new RecordManualPayment($other, null), actor: Actor::tradesman($this->company->id, $this->tradesman));
    $payment = ($this->pay)();
    ($this->morning)($queued);
    // Storno bez konzumentů: faktura připomínky je zase nezaplacená, ale pravidlo zatím čte jen událost té druhé.
    foreach ([$payment, (string) $paid->data['payment_id']] as $id) {
        expect(CompanyActions::run($this->company, new ReversePayment($id), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    }
    CompanyContext::run($this->company->id, fn () => app(ReturnedChanges::class)->handle(app(EventLog::class)->latest(PaymentReversed::class, (string) $paid->data['payment_id']) ?? throw new LogicException('Storno v logu není.')));
    $foreign = ($this->offers)();
    InvoiceReminders::consume();

    expect($foreign)->toBe([])
        ->and(($this->offers)())->toHaveCount(1);
});

it('firmy se nevidí: storno zpracované v kontextu cizí firmy nic nenajde, otázka vznikne jen ve firmě faktury', function () {
    $other = Companies::create('Dvořák');
    $queued = queuedBalanceReminder($this);
    $payment = ($this->pay)();
    ($this->morning)($queued);
    expect(CompanyActions::run($this->company, new ReversePayment($payment), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    $event = CompanyContext::run($this->company->id, fn () => app(EventLog::class)->latest(PaymentReversed::class, $payment)) ?? throw new LogicException('Storno v logu není.');

    $foreign = CompanyContext::run($other->id, function () use ($event): string {
        app(ReturnedChanges::class)->handle($event);

        return app(ReturnedChanges::class)->note(ReturnedInvoice::NAME, $this->invoice);
    });

    expect($foreign)->toBe('')
        ->and(Outbound::proposals($other))->toBe([])
        ->and(($this->offers)())->toBe([]);

    InvoiceReminders::consume();

    expect(($this->offers)())->toHaveCount(1)
        ->and(Outbound::proposals($other))->toBe([]);
});
