<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\RemindInvoice\RemindInvoiceTool;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Messages\Reminder\InvoiceReminderTemplate;
use App\Domain\Documents\Messages\Reminder\Next\InvoiceNextReminderTemplate;
use App\Domain\Documents\Rechecks\InvoiceStillOpen\InvoiceStillOpenRecheck;
use App\Domain\Proposals\Commands\ResendMessage\ResendMessageCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\Question\Contents\Handoff\Payment\PaymentChoices;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Users\Gender\FillAccountGender;
use App\Domain\Users\Names\FillAccountNameForms;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\InvoiceReminders;
use Tests\Support\Documents\Issuing;
use Tests\Support\Outbound;
use Tests\Support\Proposals;
use Tests\Support\Proposals\FixedTurnOrigins;
use Tests\Support\Proposals\SendAt;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Rooms;

/*
 * Dokud čeká otázka po stornu platby („… připomínku zákazník nedostal. Mám mu ji poslat?“, ADR 0050), další připomínka TÉŽE
 * faktury nevznikne (#2479; zakladatel 26. 12. 2026: „Ano, počkat (Doporučeno)“). Kdy otázka vznikne a co udělá „ano“,
 * hlídá `QueuedInvoiceBalanceTest`. Faktura 2026000001 je na 12 400 Kč, připomínku řemeslník schválil 23. 11. ve 22:30 na ráno.
 *
 * | Otázka čeká a | Výsledek |
 * |---|---|
 * | Bára chce připomenout z myšlení (událost i časovač splatnosti, první i další připomínka, i s povolenou oblastí) | nic nevznikne, Bára ví, na co se řemeslníka ptá |
 * | pak řekne „ano“ / „ne“ | odejde jednou zastavená / Bára smí připravit novou |
 * | jiná faktura téhož zákazníka | připomínka vznikne |
 * | řemeslník řekne „připomeň mu to“ | jeho ano patří téhle otázce; druhá karta nevznikne a odejde jedna |
 * | totéž s povolenou oblastí | totéž; Bára ví, na co se ptá, chyba nástroje to není |
 * | na otázku k platbě řekne „Nezaplatil, připomeň“ | zastavená odejde hned a otázka se stáhne, i když po ní vznikla novější neodeslaná; „ano“ na ni nic nepošle |
 * | na otázku k platbě řekne „Zatím nepřipomínat“ | myšlení počká dál |
 * | totéž, ale připomínku zastavila už dřív otázka k platbě (pak „Zaplatil“ a storno) | „ano“ by nic neposlalo, tak nedrží: myšlení připraví novou kartu |
 * | řemeslník neodpoví a Bára po dni nabídne zrušení | myšlení počká dál |
 * | přijde další platba, takže „ano“ už nic nepošle | připomínku zbytku nedrží; „ano“ na starou otázku nic nepošle |
 * | otázka je na odpověď se zůstatkem, ne na připomínku | myšlení počká, na pokyn řemeslníka karta vznikne |
 * | karta s připomínkou (první i další) vznikla těsně před otázkou a řemeslník schválí obojí, v libovolném pořadí | odejde jedna, to druhé nic nepošle a řekne, že mezitím odešla jiná |
 * | řekne „ne“, myšlení připraví novou kartu a na otázku k platbě řekne „Nezaplatil, připomeň“ | odejde zastavená; nová karta po schválení řekne totéž, a když ji neotevře, po odeslání se stáhne |
 * | po vzniku karty odejde připomínka jiné faktury | karta platí dál a po schválení odejde |
 * | „Nezaplatil, připomeň“ přijde, až když Bára nabídla otázku zrušit | zastavená odejde a otázka se stáhne |
 * Bez čekající otázky: starší připomínka puštěná až po novější se počítá jako pozdější, takže se novější nenabídne.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Proposals::registerTestModules();
    Outbound::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake([RunAssistantTurn::class, FillAccountGender::class, FillAccountNameForms::class]);
    GrantedAreas::install();
    Outbound::at('2026-11-05 10:00');
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    Issuing::bankAccount($this->company);
    $this->job = DocumentDrafts::job($this->company, '777555444');
    $this->invoice = InvoiceReminders::issued($this->company, $this->job);
    BlindFake::knows($this->invoice, 'z přípravy testu; v rozhovoru ji Bára má z hledání ve šuplíku, test ten krok vynechává');
    $this->room = CreditNotes::room($this->company, $this->invoice);
    InvoiceReminders::consume();

    $this->tradesman = Actor::tradesman($this->company->id, $this->scene->workerId);
    $this->pay = function (?int $amount = null): string {
        $paid = CompanyActions::run($this->company, new RecordManualPayment($this->invoice, $amount), actor: $this->tradesman);
        expect($paid->ok())->toBeTrue((string) $paid->reason);

        return (string) $paid->data['payment_id'];
    };
    $this->reverse = fn (string $payment) => expect(CompanyActions::run($this->company, new ReversePayment($payment), actor: $this->tradesman)->ok())->toBeTrue();
    $this->answer = function (string $card, array $answer): void {
        expect(Proposals::answer($this->company, $this->scene->workerId, $card, $answer)->ok())->toBeTrue();
        InvoiceReminders::consume();
    };
    // Karty se zprávou zákazníkovi, které na řemeslníka čekají: otázka po stornu i nová připomínka.
    $this->waiting = fn (): array => array_values(array_filter(Outbound::proposals($this->company), fn (Proposal $card): bool => $card->type === ApprovalType::NAME && $card->status === ProposalStatus::Pending));
    $this->statuses = fn (): array => array_map(fn (RoomMessage $message): ?OutboundStatus => $message->status, Outbound::outgoing($this->company, $this->room));
});

afterEach(function () {
    Turns::repairInserts();
    Outbound::resetClock();
});

/** Bára z myšlení připraví připomínku a řemeslník ji ve 22:30 schválí na ráno. */
function returnedReminderQueued(object $test, string $template = InvoiceReminderTemplate::NAME): void
{
    Outbound::at('2026-11-23 21:30');
    InvoiceReminders::thought($test->company, $test->job, $test->invoice, $template);
    Outbound::at('2026-11-23 22:30');
    ($test->answer)(($test->waiting)()[0]->id, SendAt::later($test->company, ($test->waiting)()[0]->id));
}

/** První připomínka faktury odešla 20. 11. */
function returnedReminderFirstSent(object $test): void
{
    Outbound::at('2026-11-20 09:00');
    InvoiceReminders::thought($test->company, $test->job, $test->invoice);
    ($test->answer)(($test->waiting)()[0]->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-20 09:05');
}

/** I u faktury `$invoice` čeká otázka po stornu, založená 24. 11. mezi 9:10 a 9:40. */
function returnedReminderOtherQuestion(object $test, string $invoice): void
{
    BlindFake::knows($invoice, 'z přípravy testu');
    Outbound::at('2026-11-24 09:10');
    $waiting = array_column(($test->waiting)(), 'id');
    returnedReminderThought($test, invoice: $invoice);
    $card = array_values(array_filter(($test->waiting)(), fn (Proposal $card): bool => ! in_array($card->id, $waiting, true)))[0];
    ($test->answer)($card->id, ['decision' => 'approve']);
    $paid = CompanyActions::run($test->company, new RecordManualPayment($invoice), actor: $test->tradesman);
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 09:20');
    InvoiceReminders::consume();
    ($test->reverse)((string) $paid->data['payment_id']);
    InvoiceReminders::consume();
    Outbound::at('2026-11-24 09:40');
}

/** Připomínku zastaví zapsaná platba a po jejím stornu se Bára ptá, jestli ji poslat; vrátí otázku, je 24. 11. 9:00. */
function returnedReminderQuestion(object $test, string $template = InvoiceReminderTemplate::NAME): Proposal
{
    returnedReminderQueued($test, $template);

    return returnedQuestionAfterReversal($test);
}

function returnedQuestionAfterReversal(object $test): Proposal
{
    $payment = ($test->pay)();
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 08:00');
    InvoiceReminders::consume();
    ($test->reverse)($payment);
    InvoiceReminders::consume();
    Outbound::at('2026-11-24 09:00');
    $waiting = ($test->waiting)();
    expect($waiting)->toHaveCount(1)->and($waiting[0]->payload['command']['type'])->toBe(ResendMessageCommand::NAME);

    return $waiting[0];
}

/** Karta s připomínkou vznikne po stornu platby a těsně před otázkou; je 24. 11. 9:00. @return array{Proposal, Proposal} karta, otázka */
function returnedReminderRace(object $test, string $template): array
{
    returnedReminderQueued($test, $template);
    $payment = ($test->pay)();
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 08:00');
    InvoiceReminders::consume();
    ($test->reverse)($payment);
    Outbound::at('2026-11-24 09:00');
    returnedReminderThought($test, $template);
    InvoiceReminders::consume();

    return ($test->waiting)();
}

/** Bára chce z myšlení připomínku faktury začít; kartou tah končí, odmítnutí model ještě čte. */
function returnedReminderThought(object $test, string $template = InvoiceReminderTemplate::NAME, CueKind $kind = CueKind::Event, ?string $invoice = null): FakeModel
{
    return InvoiceReminders::thought($test->company, $test->job, $invoice ?? $test->invoice, $template, $kind);
}

/** Řemeslník v rozhovoru řekne, ať fakturu připomene. @return array{string, bool} */
function returnedReminderAsked(object $test): array
{
    return ReplyTurns::results(TradesmanTurns::ask($test->scene, 'Připomeň Novákovi tu nezaplacenou fakturu.', [Reply::withToolCall(RemindInvoiceTool::NAME, ['document_id' => $test->invoice], id: 'call_remind'), Reply::withText('Vyřízeno.')]))[0];
}

/** Co se nástroj dozví o čekající otázce. */
function returnedReminderAsks(Proposal $question): string
{
    return ProposeDecision::PENDING.' '.sprintf(CardInResult::ON_CARD, $question->payload['text']);
}

/** Co karta říká po schválení. */
function returnedReminderSpoken(object $test, string $card): ?string
{
    return CompanyContext::run($test->company->id, fn () => app(ProposalTypes::class)->get(ApprovalType::NAME)->spokenAnswer(Proposal::query()->findOrFail($card)));
}

/**
 * Na otázku po stornu řekl „ne“, myšlení připravilo novou kartu a na otázku k platbě řekl v 9:05 „Nezaplatil, připomeň“:
 * zastavená připomínka čeká na odeslání. Vrátí novou kartu.
 */
function returnedReminderSuperseded(object $test): Proposal
{
    $question = returnedReminderQuestion($test);
    ($test->answer)($question->id, ['decision' => 'decline']);
    returnedReminderThought($test);
    [$card] = ($test->waiting)();
    $payment = InvoiceReminders::question($test->company, $test->room, $test->invoice);
    InvoiceReminders::consume();
    Outbound::at('2026-11-24 09:05');
    ($test->answer)($payment, ['option' => PaymentChoices::REMIND]);
    expect(($test->statuses)())->toBe([OutboundStatus::Queued]);

    return $card;
}

/** Šablony čekajících karet s připomínkou. @return list<string|null> */
function returnedReminderTemplates(object $test): array
{
    return array_map(fn (Proposal $card): ?string => $card->payload['command']['input']['reply']['template'] ?? null, ($test->waiting)());
}

it('myšlení další připomínku téže faktury nezačne a dozví se, na co se řemeslníka ptá', function (CueKind $kind, string $template, bool $granted) {
    if ($template === InvoiceNextReminderTemplate::NAME) {
        returnedReminderFirstSent($this);
    }
    $question = returnedReminderQuestion($this, $template);
    $before = ($this->statuses)();
    if ($granted) {
        GrantedAreas::install(granted: true);
    }

    $result = ReplyTurns::results(returnedReminderThought($this, $template, $kind));

    expect($result)->toBe([[returnedReminderAsks($question), true]])
        ->and(array_column(($this->waiting)(), 'id'))->toBe([$question->id])
        ->and(($this->statuses)())->toBe($before);
})->with([
    'událost' => [CueKind::Event, InvoiceReminderTemplate::NAME, false],
    'časovač splatnosti' => [CueKind::Timer, InvoiceReminderTemplate::NAME, false],
    'další připomínka' => [CueKind::Event, InvoiceNextReminderTemplate::NAME, false],
    's povolenou oblastí by odešla bez karty' => [CueKind::Event, InvoiceReminderTemplate::NAME, true],
]);

it('po odpovědi se pravidla připomínek chovají jako dosud', function (string $decision, array $statuses, array $templates) {
    $question = returnedReminderQuestion($this);
    ($this->answer)($question->id, ['decision' => $decision]);
    Outbound::dispatch('2026-11-24 09:10');

    returnedReminderThought($this);
    $first = returnedReminderTemplates($this);
    returnedReminderThought($this, InvoiceNextReminderTemplate::NAME);

    expect(($this->statuses)())->toBe($statuses)
        ->and([$first, returnedReminderTemplates($this)])->toBe($templates);
})->with([
    '„ano“: zastavená odešla, první podruhé nejde, další ano' => ['approve', [OutboundStatus::Sent], [[], [InvoiceNextReminderTemplate::NAME]]],
    '„ne“: první jde připravit znovu' => ['decline', [OutboundStatus::Withdrawn], [[InvoiceReminderTemplate::NAME], [InvoiceReminderTemplate::NAME]]],
]);

it('připomínka jiné faktury téhož zákazníka vznikne normálně', function () {
    $other = InvoiceReminders::issued($this->company, $this->job);
    BlindFake::knows($other, 'z přípravy testu');
    $question = returnedReminderQuestion($this);

    returnedReminderThought($this, invoice: $other);
    $waiting = ($this->waiting)();

    expect($waiting)->toHaveCount(2)
        ->and($waiting[0]->id)->toBe($question->id)
        ->and($waiting[1]->payload['command']['input']['reply']['text'])->toContain('2026000002');
});

it('řemeslník řekne „připomeň“: jeho ano patří čekající otázce, druhá karta nevznikne a zákazník dostane jednu zprávu', function (bool $granted) {
    $question = returnedReminderQuestion($this);
    if ($granted) {
        GrantedAreas::install(granted: true);
    }
    expect(returnedReminderAsked($this))->toBe([returnedReminderAsks($question), false]);
    $waiting = array_column(($this->waiting)(), 'id');
    Outbound::at('2026-11-24 09:01');

    ($this->answer)($question->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:10');

    expect($waiting)->toBe([$question->id])
        ->and(($this->statuses)())->toBe([OutboundStatus::Sent]);
})->with(['na kartu' => [false], 's povolenou oblastí' => [true]]);

// Zásada zakladatele 27. 12. 2026: výslovný pokyn je souhlas, podruhé se neptáme.
it('„Nezaplatil, připomeň“ pošle zastavenou připomínku hned a otázku stáhne; pozdní „ano“ už nic nepošle', function (bool $late) {
    $question = returnedReminderQuestion($this);
    $other = InvoiceReminders::issued($this->company, $this->job);
    returnedReminderOtherQuestion($this, $other);
    $waiting = array_column(($this->waiting)(), 'id');
    $payment = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    InvoiceReminders::consume();
    Outbound::at('2026-11-24 09:41');
    expect(Proposals::answer($this->company, $this->scene->workerId, $payment, ['option' => PaymentChoices::REMIND])->ok())->toBeTrue();
    if ($late) {
        // Odpověděl na obojí dřív, než se první odpověď vyřídila.
        expect(Proposals::answer($this->company, $this->scene->workerId, $question->id, ['decision' => 'approve'])->ok())->toBeTrue();
    }
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 09:50');
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 10:00');

    expect($waiting)->toHaveCount(2)
        ->and(array_column(($this->waiting)(), 'id'))->toBe([$waiting[1]])
        ->and(Proposals::load($this->company, $question->id)->status)->toBe($late ? ProposalStatus::Answered : ProposalStatus::Withdrawn)
        ->and(Proposals::answer($this->company, $this->scene->workerId, $question->id, ['decision' => 'approve'])->ok())->toBeFalse()
        ->and(($this->statuses)())->toBe([OutboundStatus::Sent, OutboundStatus::Withdrawn]);
})->with(['na otázku neodpověděl' => [false], 'odpověděl na obojí naráz' => [true]]);

it('„Nezaplatil, připomeň“ pustí připomínku, na kterou se Bára ptá, i když po ní vznikla novější a taky neodešla', function () {
    returnedReminderQueued($this);
    $first = ($this->pay)(500000);
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 08:00');
    InvoiceReminders::consume();
    Outbound::at('2026-11-24 08:10');
    returnedReminderThought($this);
    ($this->answer)(($this->waiting)()[0]->id, ['decision' => 'approve']);
    $second = ($this->pay)(100000);
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 08:30');
    InvoiceReminders::consume();
    ($this->reverse)($first);
    ($this->reverse)($second);
    $payment = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    InvoiceReminders::consume();
    Outbound::at('2026-11-24 09:00');

    ($this->answer)($payment, ['option' => PaymentChoices::REMIND]);
    Outbound::dispatch('2026-11-24 09:10');

    expect(($this->statuses)())->toBe([OutboundStatus::Sent, OutboundStatus::Withdrawn])
        ->and(($this->waiting)())->toBe([]);
});

it('Bára po dni nabídne zrušení: otázka pořád čeká a připomínku drží', function () {
    $question = returnedReminderQuestion($this);
    Outbound::at('2026-11-25 10:00');
    Proposals::followUp();
    InvoiceReminders::consume();

    expect(Proposals::load($this->company, $question->id)->status)->toBe(ProposalStatus::CancelOffered)
        ->and(ReplyTurns::results(returnedReminderThought($this)))->toBe([[returnedReminderAsks($question), true]])
        ->and(($this->waiting)())->toBe([]);
});

it('připomínku zastavila otázka k platbě a storno „Zaplatil“ ji vrátilo: po „Zatím nepřipomínat“ by „ano“ nic neposlalo, a tak nedrží', function () {
    returnedReminderQueued($this);
    $paid = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 08:00');
    InvoiceReminders::consume();
    ($this->answer)($paid, ['option' => PaymentChoices::PAID]);
    ($this->reverse)(CompanyContext::run($this->company->id, fn (): string => (string) DB::table('payments')->whereNull('reversed_at')->sole()->id));
    InvoiceReminders::consume();
    Outbound::at('2026-11-24 09:00');
    [$question] = ($this->waiting)();
    $before = ReplyTurns::results(returnedReminderThought($this));
    $hold = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    InvoiceReminders::consume();
    Outbound::at('2026-11-24 09:05');
    ($this->answer)($hold, ['option' => PaymentChoices::HOLD]);
    Outbound::at('2026-11-24 09:10');

    returnedReminderThought($this);

    expect($before)->toBe([[returnedReminderAsks($question), true]])
        ->and(returnedReminderTemplates($this))->toBe([null, InvoiceReminderTemplate::NAME]);
});

it('„Zatím nepřipomínat“ na otázku k platbě otázku po stornu neruší: myšlení dál počká', function () {
    $question = returnedReminderQuestion($this);
    $payment = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    InvoiceReminders::consume();
    ($this->answer)($payment, ['option' => PaymentChoices::HOLD]);

    expect(ReplyTurns::results(returnedReminderThought($this)))->toBe([[returnedReminderAsks($question), true]])
        ->and(array_column(($this->waiting)(), 'id'))->toBe([$question->id]);
});

it('další platba: otázka už nic nepošle, a tak připomínku zbytku nedrží; zákazník dostane jen ji', function (bool $asked) {
    $question = returnedReminderQuestion($this);
    ($this->pay)(500000);
    InvoiceReminders::consume();

    $asked ? returnedReminderAsked($this) : returnedReminderThought($this);
    $new = array_values(array_filter(($this->waiting)(), fn (Proposal $card): bool => $card->id !== $question->id));
    expect($new)->toHaveCount(1)
        ->and($new[0]->payload['command']['input']['reply']['text'])->toContain('7 400 Kč');
    ($this->answer)($question->id, ['decision' => 'approve']);
    ($this->answer)($new[0]->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:10');

    expect(($this->statuses)())->toBe([OutboundStatus::Withdrawn, OutboundStatus::Sent]);
})->with(['z myšlení' => [false], 'na pokyn' => [true]]);

it('otázka na odpověď se zůstatkem: myšlení počká, na pokyn řemeslníka karta s připomínkou vznikne', function () {
    FixedTurnOrigins::allow(InitiatedBy::Reply);
    $asked = (string) Rooms::sms($this->company, '+420777555444', 'Dobrý den, kolik mám zaplatit?')->messageId;
    Outbound::at('2026-11-23 22:30');
    $sentence = 'Faktura 2026000001 je na 12 400 Kč, splatná 19. listopadu.';
    $card = Proposals::approval($this->company, $this->room, ['type' => 'customer_reply', 'input' => ['initiated_by' => 'reply', 'reply_to_input_id' => $asked, 'reply' => [
        'text' => $sentence, 'draft' => '{claim:1}', 'claims' => [['kind' => 'invoice', 'invoice_id' => $this->invoice, 'stated' => ['outstanding' => '12 400 Kč']]],
    ]]]);
    ($this->answer)($card, SendAt::later($this->company, $card));
    $question = returnedQuestionAfterReversal($this);

    $thought = ReplyTurns::results(returnedReminderThought($this));
    $before = count(($this->waiting)());
    // Jiné faktury se odpověď netýká.
    $other = InvoiceReminders::issued($this->company, $this->job);
    BlindFake::knows($other, 'z přípravy testu');
    returnedReminderThought($this, invoice: $other);
    $templates = returnedReminderTemplates($this);
    returnedReminderAsked($this);

    expect($question->payload['text'])->toContain($sentence)
        ->and($thought)->toBe([[returnedReminderAsks($question), true]])
        ->and($before)->toBe(1)
        ->and($templates)->toBe([null, InvoiceReminderTemplate::NAME])
        ->and(returnedReminderTemplates($this))->toBe([...$templates, InvoiceReminderTemplate::NAME]);
});

it('karta s připomínkou vznikla těsně před otázkou: řemeslník ji schválit smí, a ať schválí obojí v jakémkoli pořadí, odejde jedna', function (string $template, bool $cardFirst) {
    if ($template === InvoiceNextReminderTemplate::NAME) {
        returnedReminderFirstSent($this);
    }
    $sent = ($this->statuses)();
    [$card, $question] = returnedReminderRace($this, $template);
    [$one, $two] = $cardFirst ? [$card, $question] : [$question, $card];

    Outbound::at('2026-11-24 09:05');
    ($this->answer)($one->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:10');
    ($this->answer)($two->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:20');

    expect(($this->statuses)())->toBe([...$sent, ...($cardFirst ? [OutboundStatus::Withdrawn, OutboundStatus::Sent] : [OutboundStatus::Sent])])
        ->and(returnedReminderSpoken($this, $two->id))->toBe('Schváleno, ale nešlo to: '.InvoiceStillOpenRecheck::FOLLOWED);
})->with(['první' => InvoiceReminderTemplate::NAME, 'další' => InvoiceNextReminderTemplate::NAME])->with(['napřed kartu' => true, 'napřed otázku' => false]);

it('karta zastarala, protože připomínka mezitím odešla po otázce: na „připomeň“ vznikne nová a po „ano“ odejde', function () {
    returnedReminderFirstSent($this);
    [$card, $question] = returnedReminderRace($this, InvoiceNextReminderTemplate::NAME);
    Outbound::at('2026-11-24 09:05');
    ($this->answer)($question->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:10');

    returnedReminderAsked($this);
    $new = array_values(array_filter(($this->waiting)(), fn (Proposal $waiting): bool => $waiting->id !== $card->id));
    ($this->answer)($new[0]->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:20');

    expect(($this->statuses)())->toBe([OutboundStatus::Sent, OutboundStatus::Sent, OutboundStatus::Sent]);
});

// Review #2520 kolo 2, S1: žádný údaj platit nepřestal, zákazník připomínku právě dostal.
it('karta z myšlení po „ne“ a pak „Nezaplatil, připomeň“: schválená karta řekne, že mezitím odešla jiná', function (bool $sent) {
    $card = returnedReminderSuperseded($this);
    if ($sent) {
        Outbound::dispatch('2026-11-24 09:10');
    }

    ($this->answer)($card->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:20');

    expect(returnedReminderSpoken($this, $card->id))->toBe('Schváleno, ale nešlo to: '.InvoiceStillOpenRecheck::FOLLOWED)
        ->and(($this->statuses)())->toBe([OutboundStatus::Sent]);
})->with(['jiná čeká na odeslání' => [false], 'jiná odešla' => [true]]);

it('zastaralá karta se stáhne, až jiná připomínka odejde; dokud ji jde vrátit, karta čeká', function () {
    $card = returnedReminderSuperseded($this);
    $before = Proposals::load($this->company, $card->id)->status;

    Outbound::dispatch('2026-11-24 09:10');
    InvoiceReminders::consume();

    expect($before)->toBe(ProposalStatus::Pending)
        ->and(Proposals::load($this->company, $card->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(($this->statuses)())->toBe([OutboundStatus::Sent]);
});

// Review #2520 kolo 3, L1.
it('zastaralá karta další připomínky se po odeslání jiné stáhne taky', function () {
    returnedReminderFirstSent($this);
    [$card, $question] = returnedReminderRace($this, InvoiceNextReminderTemplate::NAME);
    Outbound::at('2026-11-24 09:05');
    ($this->answer)($question->id, ['decision' => 'approve']);

    Outbound::dispatch('2026-11-24 09:10');
    InvoiceReminders::consume();

    expect(Proposals::load($this->company, $card->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(($this->statuses)())->toBe([OutboundStatus::Sent, OutboundStatus::Sent]);
});

it('připomínka jiné faktury kartu nezneplatní ani nestáhne: po schválení odejde', function () {
    returnedReminderFirstSent($this);
    Outbound::at('2026-11-24 09:00');
    returnedReminderThought($this, InvoiceNextReminderTemplate::NAME);
    [$card] = ($this->waiting)();
    $other = InvoiceReminders::issued($this->company, $this->job);
    BlindFake::knows($other, 'z přípravy testu');
    Outbound::at('2026-11-24 09:05');
    returnedReminderThought($this, invoice: $other);
    ($this->answer)(($this->waiting)()[1]->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:10');
    InvoiceReminders::consume();
    $waiting = array_column(($this->waiting)(), 'id');

    ($this->answer)($card->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:20');

    expect($waiting)->toBe([$card->id])
        ->and(($this->statuses)())->toBe([OutboundStatus::Sent, OutboundStatus::Sent, OutboundStatus::Sent]);
});

it('„Nezaplatil, připomeň“ stáhne i otázku, kterou Bára po dni nabídla zrušit', function () {
    $question = returnedReminderQuestion($this);
    Outbound::at('2026-11-25 10:00');
    Proposals::followUp();
    InvoiceReminders::consume();
    $offered = Proposals::load($this->company, $question->id)->status;
    $payment = InvoiceReminders::question($this->company, $this->room, $this->invoice);
    InvoiceReminders::consume();
    Outbound::at('2026-11-25 10:05');

    ($this->answer)($payment, ['option' => PaymentChoices::REMIND]);
    Outbound::dispatch('2026-11-25 10:10');

    expect($offered)->toBe(ProposalStatus::CancelOffered)
        ->and(Proposals::load($this->company, $question->id)->status)->toBe(ProposalStatus::Withdrawn)
        ->and(($this->statuses)())->toBe([OutboundStatus::Sent]);
});

// Review #2453 kolo 2, L2: rozhoduje, kdy připomínka odešla, ne kdy vznikla.
it('starší připomínka odešla až po novější zastavené: po dalším stornu se novější nenabídne', function () {
    returnedReminderQueued($this);
    $first = ($this->pay)(500000);
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 08:00');
    InvoiceReminders::consume();
    Outbound::at('2026-11-24 08:10');
    returnedReminderThought($this);
    ($this->answer)(($this->waiting)()[0]->id, ['decision' => 'approve']);
    $second = ($this->pay)(100000);
    InvoiceReminders::consume();
    Outbound::dispatch('2026-11-24 08:30');
    InvoiceReminders::consume();
    ($this->reverse)($first);
    ($this->reverse)($second);
    InvoiceReminders::consume();
    Outbound::at('2026-11-24 09:00');
    ($this->answer)(($this->waiting)()[0]->id, ['decision' => 'approve']);
    Outbound::dispatch('2026-11-24 09:10');
    $sent = ($this->statuses)();

    ($this->pay)(500000);
    ($this->reverse)(($this->pay)(100000));
    InvoiceReminders::consume();

    expect($sent)->toBe([OutboundStatus::Sent, OutboundStatus::Withdrawn])
        ->and(($this->waiting)())->toBe([]);
});
