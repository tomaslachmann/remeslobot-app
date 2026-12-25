<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Gate\GateVerdict;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\RecordPayment\PaymentTarget;
use App\Domain\Assistant\Tools\RecordPayment\PendingPayments;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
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
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Proposals;
use Tests\Support\Risk\GrantedAreas;

/*
 * Věta řemeslníka „Novák zaplatil“ jako platba (#52 část B) přes šev tahu s fake modelem: Bára zavolá
 * `record_payment` a bez povolení oblasti peníze z volání vznikne karta s příkazem `record_payment`. Po souhlasu
 * zapíše platbu `RecordManualPayment` za řemeslníka s časem jeho zprávy. Přeplatek a zakázka bez dokladu kartu
 * nezaloží a Bára dostane radu (zakladatel 23. 11. 2026). Že model pozná, kdo a kolik zaplatil, měří eval.
 *
 * Výsledek karty nese její text (#1685): Bára řekne částku a doklad z karty, ne ze slova řemeslníka.
 * | situace | výsledek |
 * |---|---|
 * | karta platby | `PENDING` a text karty (částka, zákazník, doklad, zbytek) |
 * | „tu menší fakturu“, model pošle číslo větší faktury | text karty té, kterou poslal, ne té, kterou řemeslník myslel |
 * | obnovený tah (i po schválení karty) | text karty, kterou založilo totéž volání |
 * | táž platba z téže zprávy už čeká | text té čekající karty |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    // Zákazník scény ze SMS nemá jméno a doklad bez jména odběratele nejde vystavit.
    $this->job = DocumentDrafts::job($this->scene->company);
    BlindFake::knows($this->job, 'zakázka z přípravy testu; v rozhovoru ji Bára má z hledání nebo z paměti nástrojů (ToolMemoryMoneyTest), test ten krok vynechává');
    Turns::drainEvents();
});

afterEach(fn () => Turns::repairInserts());

/** Vystavená faktura na `$payable` haléřů u zakázky scény. */
function sceneInvoice(Appointments $scene, string $job, int $payable): string
{
    $id = DocumentDrafts::create($scene->company, job: $job);
    $result = CompanyActions::run($scene->company, new IssueDocumentContent($id, lumpSum: $payable));
    expect($result->ok())->toBeTrue((string) $result->reason);

    return $id;
}

/**
 * Řemeslník napíše `$said` a Bára zavolá `record_payment` k zakázce `$job` s každým vstupem z `$inputs`. S `$later`
 * minutami běží tah tolik po zprávě: čas platby je čas zprávy, ne chvíle, kdy běží nástroj.
 */
function paymentCall(Appointments $scene, string $job, string $said, array ...$inputs): FakeModel
{
    return paymentCallLater($scene, $job, $said, 0, ...$inputs);
}

function paymentCallLater(Appointments $scene, string $job, string $said, int $later, array ...$inputs): FakeModel
{
    $calls = array_map(fn (array $input, int $i) => Reply::withToolCall(RecordPaymentTool::NAME, ['document_number' => null, 'amount' => null, 'another_instalment' => false, 'job_id' => $job, ...$input], id: "call_pay_{$i}"), $inputs, array_keys($inputs));
    $model = FakeModel::swap([...$calls, Reply::withText('Máš to na kartě.')]);
    Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => $said]);
    test()->travel($later)->minutes();
    TradesmanTurns::run($scene);
    Turns::drainEvents();

    return $model;
}

/** @return list<array{id: string, status: string, payload: array<string, mixed>}> */
function paymentCards(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [RecordPaymentCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'payload' => json_decode($card->payload, true)])->all());
}

function paymentResult(FakeModel $model, int $index = 0): array
{
    [$text, $error] = ReplyTurns::results($model)[$index];

    return [explode("\n\nV tomto tahu", $text)[0], $error];
}

/** Výsledek po založení karty `$card`: obecné „čeká“ a text karty (#1685). */
function pendingPayment(array $card): string
{
    return CardInResults::said($card['payload']['text']);
}

function approvePayment(Appointments $scene, string $cardId): void
{
    Proposals::answer($scene->company, $scene->workerId, $cardId, ['decision' => 'approve']);
    Turns::drainEvents();
}

function scenePayments(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn () => DB::table('payments')->get()->all());
}

function sceneDocumentState(Appointments $scene, string $documentId): BillingState
{
    return CompanyContext::run($scene->company->id, fn () => DocumentBilling::state(DocumentDrafts::load($scene->company, $documentId), $scene->company->today()));
}

/** Okamžik zprávy `$messageId` v UTC; rozhovor řemeslníka čte vlastník schématu, mimo RLS uživatele. */
function saidAt(string $messageId): string
{
    return CarbonImmutable::parse(DB::connection(Connections::OWNER)->table('conversation_entries')->where('id', $messageId)->value('created_at'))->utc()->toAtomString();
}

it('„Novák zaplatil“: z volání je karta, bez souhlasu se nic nezapíše; po souhlasu platba s časem zprávy a doklad je uhrazený', function () {
    $document = sceneInvoice($this->scene, $this->job, 237500);
    $number = CompanyContext::run($this->scene->company->id, fn () => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $document))->documentNumber);

    $model = paymentCallLater($this->scene, $this->job, 'Novák zaplatil.', 10, []);
    [$card] = paymentCards($this->scene);

    expect(paymentResult($model))->toBe([pendingPayment($card), false])
        ->and(paymentResult($model)[0])->toContain('Zapsat platbu 2 375 Kč od ')->toContain("k dokladu {$number}?")
        ->and($card['status'])->toBe('pending')
        ->and($card['payload']['text'])->toStartWith('Zapsat platbu 2 375 Kč od ')
        ->and($card['payload']['text'])->toEndWith("k dokladu {$number}? Doklad tím bude uhrazený.")
        ->and($card['payload']['command']['input'])->toMatchArray(['document_id' => $document, 'amount' => null, 'told_at' => saidAt($card['payload']['command']['input']['message_id'])])
        ->and(scenePayments($this->scene))->toBe([]);

    approvePayment($this->scene, $card['id']);

    [$payment] = scenePayments($this->scene);
    expect($payment->told_by)->toBe($this->scene->workerId)
        ->and(CarbonImmutable::parse($payment->told_at)->utc()->toAtomString())->toBe(saidAt($card['payload']['command']['input']['message_id']))
        ->and(sceneDocumentState($this->scene, $document))->toBe(BillingState::Paid);
});

it('částečná platba zavolaná dvakrát z téže zprávy dá jednu kartu a jednu platbu, zbývá 1 375 Kč', function () {
    $document = sceneInvoice($this->scene, $this->job, 237500);

    $model = paymentCall($this->scene, $this->job, 'Novák mi dal tisícovku.', ['amount' => 1000], ['amount' => 1000]);
    $cards = paymentCards($this->scene);

    expect($cards)->toHaveCount(1)
        ->and(paymentResult($model))->toBe([pendingPayment($cards[0]), false])
        // Táž platba z téže zprávy už čeká: výsledek nese text té karty.
        ->and(paymentResult($model, 1))->toBe([pendingPayment($cards[0]), false])
        ->and($cards[0]['payload']['text'])->toEndWith('Zbude zaplatit 1 375 Kč.');

    approvePayment($this->scene, $cards[0]['id']);

    expect(scenePayments($this->scene))->toHaveCount(1)
        ->and(CompanyContext::run($this->scene->company->id, fn () => DocumentBilling::outstanding(DocumentDrafts::load($this->scene->company, $document))))->toBe(137500)
        ->and(sceneDocumentState($this->scene, $document))->toBe(BillingState::Payable);
});

it('dvě různé částky z téže zprávy jsou dvě karty: „dal tisícovku a pak pětistovku“; opakovaná pětistovka nese text své karty', function () {
    sceneInvoice($this->scene, $this->job, 237500);

    $model = paymentCall($this->scene, $this->job, 'Novák dal tisícovku a pak ještě pětistovku.', ['amount' => 1000], ['amount' => 500], ['amount' => 500]);

    $cards = paymentCards($this->scene);
    expect(array_map(fn (array $card) => $card['payload']['command']['input']['amount'], $cards))->toBe([100000, 50000])
        ->and($cards[0]['payload']['text'])->not->toBe($cards[1]['payload']['text'])
        // Táž pětistovka čeká: text té karty, ne karty tisícovky (#1685, mutace review #1695).
        ->and(paymentResult($model, 2))->toBe([pendingPayment($cards[1]), false]);

    approvePayment($this->scene, $cards[0]['id']);
    approvePayment($this->scene, $cards[1]['id']);

    expect(scenePayments($this->scene))->toHaveCount(2)
        ->and(CompanyContext::run($this->scene->company->id, fn () => (int) DB::table('payment_allocations')->sum('amount')))->toBe(150000);
});

it('uhrazený doklad se nenabízí: platba bez čísla jde na jediný doklad, na kterém něco zbývá', function () {
    $paid = sceneInvoice($this->scene, $this->job, 50000);
    $open = sceneInvoice($this->scene, $this->job, 237500);
    CompanyActions::run($this->scene->company, new RecordManualPayment($paid), actor: $this->scene->tradesman());

    paymentCall($this->scene, $this->job, 'Novák zaplatil.', []);

    expect(array_map(fn (array $card) => $card['payload']['command']['input']['document_id'], paymentCards($this->scene)))->toBe([$open]);
});

it('přeplatek kartu nezaloží: Bára dostane zbytek dokladu a radu zeptat se zpět', function () {
    sceneInvoice($this->scene, $this->job, 237500);

    $model = paymentCall($this->scene, $this->job, 'Novák dal 2 500.', ['amount' => 2500]);

    expect(paymentResult($model))->toBe([sprintf(PaymentTarget::OVERPAID, '2 375 Kč'), true])
        ->and(paymentCards($this->scene))->toBe([])
        ->and(scenePayments($this->scene))->toBe([]);
});

it('zakázka bez vystaveného dokladu: platba se odmítne s radou nabídnout fakturu', function () {
    DocumentDrafts::create($this->scene->company, job: $this->job);

    $model = paymentCall($this->scene, $this->job, 'Novák zaplatil zálohu.', []);

    expect(paymentResult($model))->toBe([PaymentTarget::NO_DOCUMENT.JobDocumentChoice::PERSON_HINT, true])
        ->and(paymentCards($this->scene))->toBe([]);
});

it('víc dokladů k úhradě: bez čísla se Bára zeptá, s číslem vznikne karta k tomu dokladu', function () {
    $first = sceneInvoice($this->scene, $this->job, 237500);
    $second = sceneInvoice($this->scene, $this->job, 50000);
    $numbers = CompanyContext::run($this->scene->company->id, fn () => array_map(fn (string $id) => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $id))->documentNumber, [$first, $second]));

    $model = paymentCall($this->scene, $this->job, 'Novák zaplatil.', [], ['document_number' => $numbers[1]]);

    expect(paymentResult($model))->toBe([sprintf(PaymentTarget::WHICH, "{$numbers[0]} (zbývá 2 375 Kč), {$numbers[1]} (zbývá 500 Kč)"), true])
        ->and(array_map(fn (array $card) => $card['payload']['command']['input']['document_id'], paymentCards($this->scene)))->toBe([$second]);
});

it('s povolením oblasti peníze Bára platbu zapíše sama a řekne zbytek; dvojí volání z téže zprávy zapíše jednou (storno existuje)', function () {
    GrantedAreas::install(true, onlyType: RecordManualPayment::class);
    sceneInvoice($this->scene, $this->job, 237500);

    $model = paymentCall($this->scene, $this->job, 'Novák mi dal tisícovku.', ['amount' => 1000], ['amount' => 1000], ['amount' => 2500]);

    expect(paymentResult($model))->toBe(['Platba je zapsaná. Na dokladu zbývá zaplatit 1 375 Kč.', false])
        ->and(paymentResult($model, 1))->toBe(['Tahle platba je z téže zprávy už zapsaná a řemeslník o ní zprávu má, nic dalšího se nezapsalo. Na dokladu zbývá zaplatit 1 375 Kč.', true])
        ->and(paymentResult($model, 2))->toBe([sprintf(PaymentTarget::OVERPAID, '1 375 Kč'), true])
        ->and(paymentCards($this->scene))->toBe([])
        ->and(scenePayments($this->scene))->toHaveCount(1)
        // Řemeslník má o zápisu jednu zprávu, ne dvě (review #1438 kolo 2 S1).
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('type', NoticeType::NAME)->whereRaw("payload->>'text' like 'Platba % je zapsaná bez ptaní%'")->count()))->toBe(1);
});

it('s povolením celá platba „Novák zaplatil“: zapíše se, doklad je uhrazený a řemeslník dostane zprávu z výsledku (živý běh #1438)', function () {
    GrantedAreas::install(true, onlyType: RecordManualPayment::class);
    $document = sceneInvoice($this->scene, $this->job, 237500);
    $number = CompanyContext::run($this->scene->company->id, fn () => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $document))->documentNumber);

    $model = paymentCall($this->scene, $this->job, 'Novák zaplatil 2 375.', ['amount' => null]);

    $notices = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->pluck('payload')->map(fn (string $payload) => json_decode($payload, true)['text'] ?? '')->all());
    expect(paymentResult($model))->toBe(['Platba je zapsaná. Doklad je uhrazený.', false])
        ->and(scenePayments($this->scene))->toHaveCount(1)
        ->and(sceneDocumentState($this->scene, $document))->toBe(BillingState::Paid)
        ->and(array_values(array_filter($notices, fn (string $text) => str_starts_with($text, 'Platba 2 375 Kč od Jan Novák'))))->toHaveCount(1)
        ->and(implode(' ', $notices))->toContain("k dokladu {$number} je zapsaná bez ptaní (oblast peníze je povolená). Doklad je uhrazený.");
});

it('karta z dřívější zprávy čeká a řemeslník povolí oblast peníze: zápis se zastaví a Bára se zeptá; s another_instalment zapíše (review #1438 S2)', function () {
    GrantedAreas::install(false, onlyType: RecordManualPayment::class);
    $document = sceneInvoice($this->scene, $this->job, 237500);
    paymentCall($this->scene, $this->job, 'Novák mi dal tisícovku.', ['amount' => 1000]);
    expect(paymentCards($this->scene))->toHaveCount(1);
    $number = CompanyContext::run($this->scene->company->id, fn () => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $document))->documentNumber);
    GrantedAreas::$granted = true;

    $again = paymentCall($this->scene, $this->job, 'Ta tisícovka od Nováka.', ['amount' => 1000]);
    expect(paymentResult($again))->toBe([sprintf(PendingPayments::ALREADY_PENDING, $number, '1 000 Kč'), true])
        ->and(scenePayments($this->scene))->toBe([]);

    $instalment = paymentCall($this->scene, $this->job, 'Ne, to je další splátka.', ['amount' => 1000, 'another_instalment' => true]);
    expect(paymentResult($instalment))->toBe(['Platba je zapsaná. Na dokladu zbývá zaplatit 1 375 Kč.', false])
        ->and(scenePayments($this->scene))->toHaveCount(1)
        ->and(paymentCards($this->scene))->toHaveCount(1);
});

it('člen firmy: žádná karta a v odpovědi nástroje žádná částka ani číslo dokladu, bez povolení i s ním', function (bool $granted) {
    GrantedAreas::install($granted, onlyType: RecordManualPayment::class);
    sceneInvoice($this->scene, $this->job, 237500);
    $member = Companies::user();
    Companies::addMember($this->scene->company, $member, 'member');
    $memberScene = new Appointments($this->scene->company, $member->id, $this->scene->customerId, $this->scene->jobId);

    $model = paymentCall($memberScene, $this->job, 'Novák zaplatil.', [], ['amount' => 2500]);

    expect(paymentResult($model))->toBe([PaymentTarget::OWNER_ONLY, true])
        ->and(paymentResult($model, 1))->toBe([PaymentTarget::OWNER_ONLY, true])
        ->and(PaymentTarget::OWNER_ONLY)->not->toContain('Kč')
        ->and(paymentCards($this->scene))->toBe([])
        ->and(scenePayments($this->scene))->toBe([]);
})->with(['bez povolení' => false, 's povolením' => true]);

it('čekající karta k dokladu z dřívější zprávy: Bára se zeptá, další splátka s another_instalment založí druhou kartu', function () {
    $document = sceneInvoice($this->scene, $this->job, 237500);
    $number = CompanyContext::run($this->scene->company->id, fn () => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $document))->documentNumber);
    paymentCall($this->scene, $this->job, 'Novák dal tisícovku.', ['amount' => 1000]);

    $again = paymentCall($this->scene, $this->job, 'Jo, ta tisícovka od Nováka byla hotově.', ['amount' => 1000]);
    expect(paymentResult($again))->toBe([sprintf(PendingPayments::ALREADY_PENDING, $number, '1 000 Kč'), true])
        ->and(paymentCards($this->scene))->toHaveCount(1);

    $instalment = paymentCall($this->scene, $this->job, 'Ne, to byla další splátka.', ['amount' => 1000, 'another_instalment' => true]);
    $cards = paymentCards($this->scene);
    expect($cards)->toHaveCount(2)
        ->and(paymentResult($instalment))->toBe([pendingPayment($cards[1]), false]);
});

it('jediný otevřený doklad a číslo, které na zakázce není: Bára se zeptá, karta k jedinému dokladu nevznikne', function () {
    $document = sceneInvoice($this->scene, $this->job, 237500);
    $number = CompanyContext::run($this->scene->company->id, fn () => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $document))->documentNumber);

    $model = paymentCall($this->scene, $this->job, 'Novák zaplatil fakturu 2099000001.', ['document_number' => '2099000001']);

    expect(paymentResult($model))->toBe([sprintf(PaymentTarget::UNKNOWN, '2099000001', "{$number} (zbývá 2 375 Kč)"), true])
        ->and(paymentCards($this->scene))->toBe([]);
});

it('nástroj má jen řemeslník, zákazník ani telefon ho nedostanou', function () {
    expect(app(RecordPaymentTool::class)->modes())->toBe([AssistantMode::Tradesman]);
});

it('„zaplatil tu menší fakturu“ a model pošle číslo té větší: výsledek nese částku a doklad karty, kterou založil (#1685)', function () {
    $smaller = sceneInvoice($this->scene, $this->job, 64000);
    $larger = sceneInvoice($this->scene, $this->job, 312000);
    [$smallNumber, $largeNumber] = CompanyContext::run($this->scene->company->id, fn () => array_map(fn (string $id) => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $id))->documentNumber, [$smaller, $larger]));

    $model = paymentCall($this->scene, $this->job, 'Zaplatil tu menší fakturu.', ['document_number' => $largeNumber]);
    [$card] = paymentCards($this->scene);
    [$text, $error] = paymentResult($model);

    expect($error)->toBeFalse()
        ->and($text)->toBe(pendingPayment($card))
        ->and($text)->toContain('Zapsat platbu 3 120 Kč od ')->toContain("k dokladu {$largeNumber}?")
        ->and($text)->not->toContain('640 Kč')->not->toContain($smallNumber);
});

it('obnovený tah přes bránu vrátí text karty, kterou založilo totéž volání, i když ji řemeslník mezitím schválil (#1685)', function () {
    sceneInvoice($this->scene, $this->job, 237500);
    $said = (string) Str::uuid7();
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Novák zaplatil.'], entryId: $said);
    // Volání brány mimo tah s pevným klíčem: opakované volání je obnovený tah (vzor ReversePaymentToolTest).
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, $said, 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $this->scene->workerId));
    $call = new ToolCall('call_restored', RecordPaymentTool::NAME, (string) json_encode(['job_id' => $this->job, 'document_number' => null, 'amount' => null, 'another_instalment' => false]));
    $gate = fn () => app(ProposeDecision::class)->apply($call, $run, new GateVerdict(ProposeDecision::NAME));

    $first = $gate();
    Turns::drainEvents();
    [$card] = paymentCards($this->scene);
    approvePayment($this->scene, $card['id']);
    $again = $gate();

    expect(paymentCards($this->scene))->toHaveCount(1)
        ->and([$first->text, $first->isError])->toBe([pendingPayment($card), false])
        ->and([$again->text, $again->isError, $again->proposalId])->toBe([$first->text, false, $first->proposalId]);
});

it('s povolením oblasti peníze, když táž platba z téže zprávy čeká na kartě: nic se nezapíše, chyba nese text té karty (#1685)', function () {
    sceneInvoice($this->scene, $this->job, 237500);
    $said = (string) Str::uuid7();
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Novák mi dal tisícovku.'], entryId: $said);
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, $said, 'test-1', CarbonImmutable::now());
    $actor = Actor::assistantFor($this->scene->company->id, $this->scene->workerId);
    $call = new ToolCall('call_paid', RecordPaymentTool::NAME, (string) json_encode(['job_id' => $this->job, 'document_number' => null, 'amount' => 1000, 'another_instalment' => false]));
    app(ProposeDecision::class)->apply($call, new ToolRun($turn, TurnKey::call($turn->id, 1, 0), $actor), new GateVerdict(ProposeDecision::NAME));
    Turns::drainEvents();
    [$card] = paymentCards($this->scene);

    // Druhé volání z téže zprávy, tentokrát puštěné k provedení (oblast peníze povolená).
    $outcome = app(RecordPaymentTool::class)->run($call, new ToolRun($turn, TurnKey::call($turn->id, 1, 1), $actor));

    expect([$outcome->text, $outcome->isError, $outcome->memory->replaysInputOnly])->toBe([pendingPayment($card), true, true])
        ->and(scenePayments($this->scene))->toBe([]);
});

it('částka jako číslo, jak zní (#2068): na kartě v haléřích; neplatná částka kartu nezaloží a nikdy neznamená celý zbytek', function (mixed $said, ?int $card, ?string $refusal) {
    sceneInvoice($this->scene, $this->job, 237500);

    $model = paymentCall($this->scene, $this->job, 'Novák mi dal 1 200,50.', ['amount' => $said]);
    $cards = paymentCards($this->scene);

    expect(array_map(fn (array $card) => $card['payload']['command']['input']['amount'], $cards))->toBe($card === null ? [] : [$card])
        ->and(paymentResult($model))->toBe($refusal === null ? [pendingPayment($cards[0]), false] : [$refusal, true])
        ->and(scenePayments($this->scene))->toBe([]);
})->with([
    '1 200 Kč jako 1200' => [1200, 120000, null],
    '1 200,50 Kč jako 1200.5' => [1200.5, 120050, null],
    'celé číslo s nulami 1200.0' => [1200.0, 120000, null],
    'nula' => [0, null, PaymentTarget::NOT_RECORDED.'Zaplacená částka musí být kladná.'],
    'záporná' => [-1200, null, PaymentTarget::INVALID_AMOUNT],
    // Text a pravdivostní hodnotu zastaví už kontrola schématu v bráně, i ta je chyba, ne celý zbytek.
    'text místo čísla' => ['1200', null, ToolInputStep::INVALID_INPUT.' /amount: The data (string) must match the type: number, null'],
    'víc než dvě desetinná místa' => [1200.555, null, PaymentTarget::INVALID_AMOUNT],
    'pravdivostní hodnota' => [true, null, ToolInputStep::INVALID_INPUT.' /amount: The data (boolean) must match the type: number, null'],
]);

it('bez pole amount se platba nezapíše: chybějící částka není celý zbytek (#2068)', function () {
    sceneInvoice($this->scene, $this->job, 237500);
    $model = FakeModel::swap([Reply::withToolCall(RecordPaymentTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'another_instalment' => false], id: 'call_pay_0'), Reply::withText('Kolik zaplatil?')]);
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Novák zaplatil.']);
    TradesmanTurns::run($this->scene);
    Turns::drainEvents();

    // Volání mimo bránu (pojistka nástroje): bez amount taky rada, ne celý zbytek.
    $said = (string) Str::uuid7();
    Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => 'Novák zaplatil.'], entryId: $said);
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, $said, 'test-1', CarbonImmutable::now());
    $call = new ToolCall('call_direct', RecordPaymentTool::NAME, (string) json_encode(['job_id' => $this->job, 'document_number' => null, 'another_instalment' => false]));
    $direct = app(RecordPaymentTool::class)->defer($call, new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $this->scene->workerId)));

    expect(paymentResult($model))->toBe([ToolInputStep::INVALID_INPUT.' /: The required properties (amount) are missing', true])
        ->and($direct)->toBeInstanceOf(ToolOutcome::class)
        ->and([$direct->text, $direct->isError])->toBe([PaymentTarget::INVALID_AMOUNT, true])
        ->and(paymentCards($this->scene))->toBe([]);
});

it('záměna o dva řády nejde tiše (#2068): haléře ze zvyku narazí na zbytek dokladu, 12 místo 1 200 řekne karta i Bára jako „12 Kč“', function () {
    sceneInvoice($this->scene, $this->job, 237500);

    $habit = paymentCall($this->scene, $this->job, 'Novák mi dal 1 200.', ['amount' => 120000]);
    $small = paymentCall($this->scene, $this->job, 'Novák mi dal 1 200.', ['amount' => 12]);
    [$card] = paymentCards($this->scene);

    expect(paymentResult($habit))->toBe([sprintf(PaymentTarget::OVERPAID, '2 375 Kč'), true])
        ->and($card['payload']['command']['input']['amount'])->toBe(1200)
        ->and($card['payload']['text'])->toStartWith('Zapsat platbu 12 Kč od ')
        ->and(paymentResult($small))->toBe([pendingPayment($card), false])
        ->and(scenePayments($this->scene))->toBe([]);
});
