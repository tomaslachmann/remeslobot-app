<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\RecordPayment\PaymentTarget;
use App\Domain\Assistant\Tools\RecordPayment\PendingPayments;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\RecordPayment\Watcher\RecordPaymentOnAnswerTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Company\Company;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\CardInResults;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;

/*
 * Zápis platby z odpovědi řemeslníka na otázku myšlení (#1520, story #1516 UC-1 krok 4a): „Zaplatil?“ → „jo, celé“.
 * Šev 3: fake model, skutečný myslící tah z podnětu odpovědi, skutečný nástroj `record_payment_on_answer`. Že model
 * z odpovědi pozná zaplaceno a částku (a u „ne“ nástroj nezavolá), měří eval (#1525).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Zaplatil?“ → „jo, celé“ | karta zapsat celý zbytek, čas a klíč z odpovědi; po souhlasu platba za řemeslníka, doklad uhrazený |
 * | „poslal jen 5 000“ | karta 5 000, zbude zbytek |
 * | „poslal 15 000“ při zbytku 12 400 | karta nevznikne, rada zeptat se zpět |
 * | karta platby z rozhovoru už čeká | druhá nevznikne |
 * | totéž volání z téže odpovědi dvakrát | jedna karta, druhé volání dostane její text |
 * | z téže odpovědi jiná částka, karta už čeká | druhá nevznikne, rada „už čeká“ s částkou čekající karty |
 * | otázka bez odpovědi | odmítnuto třídou rizika, karta nevznikne |
 * | odpověď nad jinou zakázkou téhož zákazníka | odmítnuto, karta nevznikne |
 * | odpověď, jejíž podnět vzal dřívější tah | odmítnuto, karta nevznikne |
 * | faktura bez zakázky (na kontakt, ADR 0002), otázka nad místností zákazníka | karta platby; s jiným zákazníkem nebo otázkou nad zakázkou odmítnuto; staré ID sloučeného zákazníka vede na výsledného |
 * | karta z myšlení čeká, řemeslník pak v rozhovoru řekne „poslal 5 000“ | druhá karta nevznikne, Bára se ho zeptá, jestli jde o další splátku |
 * | provedení bez karty | nic se nezapíše |
 *
 * Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

const PAYMENT_ANSWER_INVOICE = 1240000;

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class]);
    Proposals::registerTestModules();
    $this->company = Companies::create('Hájek podlahy');
    $this->tradesman = Proposals::tradesman($this->company);
    // Zákazník zakázky s číslem, ze kterého už napsal: jeho místnost vznikne z příchozí SMS.
    $this->job = DocumentDrafts::job($this->company, '+420777123456');
    $this->room = ReplyTurns::room($this->company);
    $this->person = CompanyContext::run($this->company->id, fn () => (string) Jobs::load($this->company, $this->job)->customer_person_id);
    BlindFake::knows($this->job, 'zakázka z přípravy testu; složka ji ukáže, ale test ji nečte');
    BlindFake::knows($this->person, 'zákazník zakázky z přípravy testu; složka ho ukáže, ale test ji nečte');
    $this->invoice = DocumentDrafts::create($this->company, job: $this->job);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($this->invoice, lumpSum: PAYMENT_ANSWER_INVOICE))->ok())->toBeTrue();
    $this->number = CompanyContext::run($this->company->id, fn () => IssuedPayment::of(DocumentDrafts::load($this->company, $this->invoice))->documentNumber);
});

/** Otázka Hlídače „Zaplatil?“ nad zakázkou nebo místností; vrátí ID karty. */
function paymentQuestion(Company $company, string $subjectId, string $subjectType = 'job'): string
{
    $turn = Turns::finished($company, AssistantMode::Watcher, $subjectId, $subjectType);
    $card = Proposals::id(Proposals::send($company, Proposals::make('question', ['kind' => 'text', 'text' => 'Novák má fakturu 12 400 Kč 3 dny po splatnosti. Zaplatil?', 'options' => ['zaplatil', 'nezaplatil']], $subjectId, subjectType: $subjectType, turnId: $turn)));
    BlindFake::knows($card, 'karta, na kterou model v testu odkazuje, je vstup tahu jen přes podnět');
    Turns::drainEvents();

    return $card;
}

function paymentAnswer(Company $company, string $tradesman, string $card): void
{
    expect(Proposals::answer($company, $tradesman, $card, ['option' => 'zaplatil'])->ok())->toBeTrue();
    Turns::drainEvents();
}

/** Myslící tah nad zakázkou nebo místností; odpovědi modelu v pořadí volání. @param list<Reply> $replies */
function paymentThought(Company $company, string $subjectId, array $replies, string $subjectType = 'job'): FakeModel
{
    $model = FakeModel::swap($replies);
    app(AssistantTurns::class)->run($company->id, $subjectType, $subjectId, AssistantMode::Watcher);
    Turns::drainEvents();

    return $model;
}

/** Volání `record_payment_on_answer`; `$amount` je částka, jak ji model říká (5 000 Kč = 5000), `null` celý zbytek. */
function paymentOnAnswer(?string $job, string $card, int|float|null $amount = null, string $id = 'call_pay', ?string $person = null): Reply
{
    return Reply::withToolCall(RecordPaymentOnAnswerTool::NAME, ['card_id' => $card, 'job_id' => $job === null ? null : "jobs/{$job}", 'person_id' => $person === null ? null : "people/{$person}", 'document_number' => null, 'amount' => $amount], id: $id);
}

/** Podnět nad subjektem z události, která s odpovědí na kartu nesouvisí. */
function paymentOtherCue(Company $company, string $subjectId, string $subjectType = 'job'): void
{
    CompanyActions::run($company, new RecordCue($subjectType, $subjectId, CueKind::Event, (string) Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $company->timezone->localDate(now())));
}

/** @return list<array{id: string, subject_type: string, status: string, payload: array<string, mixed>}> */
function paymentAnswerCards(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [RecordPaymentCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'subject_type' => $card->subject_type, 'status' => $card->status, 'payload' => json_decode($card->payload, true)])->all());
}

function paymentAnswerResult(FakeModel $model, int $index = 0): array
{
    [$text, $error] = ReplyTurns::results($model)[$index];

    return [explode("\n\nV tomto tahu", $text)[0], $error];
}

function answeredAt(Company $company, string $card): string
{
    return Proposals::load($company, $card)->answered_at?->utc()->toAtomString() ?? '';
}

function answerPayments(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('payments')->get()->all());
}

it('„Zaplatil?“ → „jo, celé“ nebo „poslal jen 5 000“: karta platby z odpovědi, bez souhlasu nic; po souhlasu platba za řemeslníka s časem odpovědi', function (int|float|null $amount, ?int $hellers, string $rest, int $outstanding, string $subjectType) {
    $subjectId = $subjectType === 'job' ? $this->job : $this->room;
    $question = paymentQuestion($this->company, $subjectId, $subjectType);
    $this->travel(5)->minutes();
    paymentAnswer($this->company, $this->tradesman, $question);
    $this->travel(10)->minutes();

    $model = paymentThought($this->company, $subjectId, [paymentOnAnswer($this->job, $question, $amount), ReplyTurns::silent()], $subjectType);
    [$card] = paymentAnswerCards($this->company);

    expect(paymentAnswerResult($model))->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['status'])->toBe('pending')
        ->and($card['subject_type'])->toBe($subjectType)
        ->and($card['payload']['text'])->toEndWith("k dokladu {$this->number}? {$rest}")
        ->and($card['payload']['command']['input'])->toEqual(['document_id' => $this->invoice, 'amount' => $hellers, 'told_at' => answeredAt($this->company, $question), 'message_id' => $question])
        ->and(answerPayments($this->company))->toBe([]);

    expect(Proposals::answer($this->company, $this->tradesman, $card['id'], ['decision' => 'approve'])->ok())->toBeTrue();
    Turns::drainEvents();

    [$payment] = answerPayments($this->company);
    expect($payment->told_by)->toBe($this->tradesman)
        ->and(CarbonImmutable::parse($payment->told_at)->utc()->toAtomString())->toBe(answeredAt($this->company, $question))
        ->and(CompanyContext::run($this->company->id, fn () => DocumentBilling::outstanding(DocumentDrafts::load($this->company, $this->invoice))))->toBe($outstanding);
})->with([
    'celé, otázka nad zakázkou' => [null, null, 'Doklad tím bude uhrazený.', 0, 'job'],
    'jen 5 000, otázka nad místností zákazníka' => [5000, 500000, 'Zbude zaplatit 7 400 Kč.', 740000, 'room'],
    'jen 5 000,50 jako 5000.5 (#2068)' => [5000.5, 500050, 'Zbude zaplatit 7 399,50 Kč.', 739950, 'job'],
]);

it('neplatná částka z odpovědi kartu nezaloží a neznamená celý zbytek (#2068)', function (float|int $said) {
    $question = paymentQuestion($this->company, $this->job);
    paymentAnswer($this->company, $this->tradesman, $question);

    $model = paymentThought($this->company, $this->job, [paymentOnAnswer($this->job, $question, $said), ReplyTurns::silent()]);

    expect(paymentAnswerResult($model))->toBe([PaymentTarget::INVALID_AMOUNT, true])
        ->and(paymentAnswerCards($this->company))->toBe([]);
})->with(['záporná' => [-5000], 'víc než dvě desetinná místa' => [5000.555]]);

it('„poslal 15 000“ při zbytku 12 400: karta nevznikne a výsledek radí zeptat se zpět', function () {
    $question = paymentQuestion($this->company, $this->job);
    paymentAnswer($this->company, $this->tradesman, $question);

    $model = paymentThought($this->company, $this->job, [paymentOnAnswer($this->job, $question, 15000), ReplyTurns::silent()]);

    expect(paymentAnswerResult($model))->toBe([sprintf(PaymentTarget::OVERPAID, SpokenAmount::of(PAYMENT_ANSWER_INVOICE)), true])
        ->and(paymentAnswerCards($this->company))->toBe([]);
});

it('karta platby z rozhovoru k témuž dokladu už čeká: druhá nevznikne', function () {
    $input = ['document_id' => $this->invoice, 'amount' => 500000, 'told_at' => now()->utc()->toAtomString(), 'message_id' => (string) Str::uuid7()];
    Proposals::id(Proposals::raise($this->company, 'approval', ['command' => ['type' => RecordPaymentCommand::NAME, 'input' => $input]], $this->tradesman, subjectType: 'conversation'));
    $question = paymentQuestion($this->company, $this->job);
    paymentAnswer($this->company, $this->tradesman, $question);

    $model = paymentThought($this->company, $this->job, [paymentOnAnswer($this->job, $question), ReplyTurns::silent()]);

    expect(paymentAnswerResult($model))->toBe([sprintf(PendingPayments::WAITING_ON_ANSWER, $this->number, SpokenAmount::of(500000)), true])
        ->and(array_column(paymentAnswerCards($this->company), 'subject_type'))->toBe(['conversation']);
});

it('totéž volání z téže odpovědi dvakrát: jedna karta, druhé volání dostane její text', function () {
    $question = paymentQuestion($this->company, $this->job);
    paymentAnswer($this->company, $this->tradesman, $question);

    $model = paymentThought($this->company, $this->job, [paymentOnAnswer($this->job, $question), paymentOnAnswer($this->job, $question, id: 'call_pay_again'), ReplyTurns::silent()]);
    $cards = paymentAnswerCards($this->company);

    expect($cards)->toHaveCount(1)
        ->and(paymentAnswerResult($model, 1))->toBe([CardInResults::said($cards[0]['payload']['text']), false]);
});

it('z téže odpovědi jiná částka, když karta platby už čeká: druhá nevznikne a výsledek nenese text cizí karty', function () {
    $question = paymentQuestion($this->company, $this->job);
    paymentAnswer($this->company, $this->tradesman, $question);

    $model = paymentThought($this->company, $this->job, [paymentOnAnswer($this->job, $question, 5000), paymentOnAnswer($this->job, $question, 3000, 'call_pay_other'), ReplyTurns::silent()]);

    expect(paymentAnswerCards($this->company))->toHaveCount(1)
        ->and(paymentAnswerResult($model, 1))->toBe([sprintf(PendingPayments::WAITING_ON_ANSWER, $this->number, SpokenAmount::of(500000)), true]);
});

it('otázka bez odpovědi: karta platby nevznikne, odmítne to třída rizika', function () {
    $question = paymentQuestion($this->company, $this->job);
    paymentOtherCue($this->company, $this->job);

    $model = paymentThought($this->company, $this->job, [paymentOnAnswer($this->job, $question), ReplyTurns::silent()]);

    [$text, $error] = paymentAnswerResult($model);
    expect($error)->toBeTrue()
        ->and($text)->toContain('Zákazník tohle změnit nesmí')
        ->and(paymentAnswerCards($this->company))->toBe([]);
});

it('odpověď nad jinou zakázkou téhož zákazníka: karta platby k téhle zakázce nevznikne', function () {
    $other = Jobs::create($this->company, $this->person, 'Kuchyň Nováková');
    $question = paymentQuestion($this->company, $other);
    paymentAnswer($this->company, $this->tradesman, $question);

    $model = paymentThought($this->company, $other, [paymentOnAnswer($this->job, $question), ReplyTurns::silent()]);

    expect(paymentAnswerResult($model)[0])->toContain('Zákazník tohle změnit nesmí')
        ->and(paymentAnswerCards($this->company))->toBe([]);
});

it('odpověď, jejíž podnět vzal dřívější tah: další myšlení z jiného podnětu kartu platby nezaloží', function () {
    $question = paymentQuestion($this->company, $this->job);
    paymentAnswer($this->company, $this->tradesman, $question);
    paymentThought($this->company, $this->job, [ReplyTurns::silent()]);
    paymentOtherCue($this->company, $this->job);

    $model = paymentThought($this->company, $this->job, [paymentOnAnswer($this->job, $question), ReplyTurns::silent()]);

    expect(paymentAnswerResult($model)[0])->toContain('Zákazník tohle změnit nesmí')
        ->and(paymentAnswerCards($this->company))->toBe([]);
});

it('faktura bez zakázky (na kontakt, ADR 0002): odpověď na otázku nad místností zákazníka dá kartu platby', function () {
    PersonDocuments::move($this->company, $this->invoice, $this->person);
    $question = paymentQuestion($this->company, $this->room, 'room');
    paymentAnswer($this->company, $this->tradesman, $question);

    $model = paymentThought($this->company, $this->room, [paymentOnAnswer(null, $question, person: $this->person), ReplyTurns::silent()], 'room');
    [$card] = paymentAnswerCards($this->company);

    expect(paymentAnswerResult($model))->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['payload']['command']['input']['document_id'])->toBe($this->invoice);
});

it('faktura bez zakázky: odpověď nad místností jednoho zákazníka nedá kartu platby jinému zákazníkovi', function () {
    $stranger = People::create($this->company, 'Petr Kučera', '777000111');
    BlindFake::knows($stranger, 'jiný zákazník z přípravy testu');
    $invoice = DocumentDrafts::create($this->company, job: DocumentDrafts::job($this->company));
    PersonDocuments::move($this->company, $invoice, $stranger);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($invoice, lumpSum: PAYMENT_ANSWER_INVOICE))->ok())->toBeTrue();
    $question = paymentQuestion($this->company, $this->room, 'room');
    paymentAnswer($this->company, $this->tradesman, $question);

    $model = paymentThought($this->company, $this->room, [paymentOnAnswer(null, $question, person: $stranger), ReplyTurns::silent()], 'room');

    expect(paymentAnswerResult($model)[0])->toContain('Zákazník tohle změnit nesmí')
        ->and(paymentAnswerCards($this->company))->toBe([]);
});

it('faktura bez zakázky: odpověď na otázku nad zakázkou zákazníka (ne nad jeho místností) kartu platby nedá', function () {
    PersonDocuments::move($this->company, $this->invoice, $this->person);
    $question = paymentQuestion($this->company, $this->job);
    paymentAnswer($this->company, $this->tradesman, $question);

    $model = paymentThought($this->company, $this->job, [paymentOnAnswer(null, $question, person: $this->person), ReplyTurns::silent()]);

    expect(paymentAnswerResult($model)[0])->toContain('Zákazník tohle změnit nesmí')
        ->and(paymentAnswerCards($this->company))->toBe([]);
});

it('faktura bez zakázky u sloučeného zákazníka: staré ID z dřívějšího výsledku vede na výsledného a dá kartu platby', function () {
    $old = People::create($this->company, 'Honza Novák', '777000222');
    BlindFake::knows($old, 'sloučený zákazník z přípravy testu');
    People::merge($this->company, $old, $this->person);
    PersonDocuments::move($this->company, $this->invoice, $this->person);
    $question = paymentQuestion($this->company, $this->room, 'room');
    paymentAnswer($this->company, $this->tradesman, $question);

    $model = paymentThought($this->company, $this->room, [paymentOnAnswer(null, $question, person: $old), ReplyTurns::silent()], 'room');
    [$card] = paymentAnswerCards($this->company);

    expect(paymentAnswerResult($model))->toBe([CardInResults::said($card['payload']['text']), false])
        ->and($card['payload']['command']['input']['document_id'])->toBe($this->invoice);
});

it('karta z myšlení čeká a řemeslník pak v rozhovoru řekne „poslal 5 000“: druhá karta nevznikne, Bára se zeptá na splátku', function () {
    TradesmanTurns::install();
    $question = paymentQuestion($this->company, $this->job);
    paymentAnswer($this->company, $this->tradesman, $question);
    paymentThought($this->company, $this->job, [paymentOnAnswer($this->job, $question, 5000), ReplyTurns::silent()]);
    $scene = new Appointments($this->company, $this->tradesman, $this->person, $this->job);

    $model = TradesmanTurns::ask($scene, 'Novák poslal 5 000.', [Reply::withToolCall(RecordPaymentTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'amount' => 5000, 'another_instalment' => false], id: 'call_said'), Reply::withText('Platbu už máš ke schválení, je to další splátka?')]);
    Turns::drainEvents();

    expect(paymentAnswerResult($model))->toBe([sprintf(PendingPayments::ALREADY_PENDING, $this->number, SpokenAmount::of(500000)), true])
        ->and(array_column(paymentAnswerCards($this->company), 'subject_type'))->toBe(['job']);
});

it('provedení bez karty nic nezapíše', function () {
    $turn = new AssistantTurn((string) Str::uuid7(), $this->company->id, AssistantMode::Watcher, 'job', $this->job, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $outcome = app(RecordPaymentOnAnswerTool::class)->run(new ToolCall('call_pay', RecordPaymentOnAnswerTool::NAME, (string) json_encode(['card_id' => (string) Str::uuid7(), 'job_id' => $this->job, 'document_number' => null, 'amount' => null])), new ToolRun($turn, 'key', Actor::assistant($this->company->id)));

    expect($outcome->text)->toBe(RecordPaymentOnAnswerTool::CARD_ONLY)
        ->and($outcome->isError)->toBeTrue()
        ->and(answerPayments($this->company))->toBe([]);
});
