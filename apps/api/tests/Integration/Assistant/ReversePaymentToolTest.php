<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\ReversePayment\ReversalTarget;
use App\Domain\Assistant\Tools\ReversePayment\ReversePaymentTool;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Billing\BillingState;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Commands\ReversePayment\ReversePaymentCommand;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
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
 * Věta řemeslníka „Novák to nezaplatil, spletl jsem se“ jako storno platby (#52 část C) přes šev tahu s fake modelem:
 * Bára zavolá `reverse_payment` a z volání vznikne karta s příkazem `reverse_payment` (společná kostra CommandCards).
 * Storno je vždy na kartě (zakladatel 23. 11. 2026); po souhlasu je platba stornovaná a doklad znovu k úhradě. Že
 * model pozná, kterou platbu řemeslník myslí, měří eval.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->job = DocumentDrafts::job($this->scene->company);
    BlindFake::knows($this->job, 'zakázka z přípravy testu; v rozhovoru ji Bára má z hledání nebo z paměti nástrojů (ToolMemoryMoneyTest), test ten krok vynechává');
    Turns::drainEvents();

    $this->invoice = function (int $payable): string {
        $id = DocumentDrafts::create($this->scene->company, job: $this->job);
        $result = CompanyActions::run($this->scene->company, new IssueDocumentContent($id, lumpSum: $payable));
        expect($result->ok())->toBeTrue((string) $result->reason);

        return $id;
    };
    $this->pay = function (string $document, int $amount): string {
        $result = CompanyActions::run($this->scene->company, new RecordManualPayment($document, $amount), actor: Actor::tradesman($this->scene->company->id, $this->scene->workerId));
        expect($result->ok())->toBeTrue((string) $result->reason);

        return CompanyContext::run($this->scene->company->id, fn () => (string) DB::table('payment_allocations')->where('document_id', $document)->orderByDesc('created_at')->value('payment_id'));
    };
    // Řemeslník napíše `$said` a Bára zavolá `reverse_payment` k zakázce scény s každým vstupem z `$inputs`.
    // Totéž v rozhovoru jiného uživatele firmy (`$scene`).
    $this->reverseIn = function (Appointments $scene, string $said, array ...$inputs): FakeModel {
        $calls = array_map(fn (array $input, int $i) => Reply::withToolCall(ReversePaymentTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'payment_id' => null, ...$input], id: "call_rev_{$i}"), $inputs, array_keys($inputs));
        $model = FakeModel::swap([...$calls, Reply::withText('Máš to na kartě.')]);
        Conversations::append($scene->tradesman(), $scene->workerId, 'text_user', ['text' => $said]);
        TradesmanTurns::run($scene);
        Turns::drainEvents();

        return $model;
    };
    $this->reverse = function (string $said, array ...$inputs): FakeModel {
        $model = ($this->reverseIn)($this->scene, $said, ...$inputs);

        return $model;
    };
    $this->result = function (FakeModel $model, int $index = 0): array {
        [$text, $error] = ReplyTurns::results($model)[$index];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [ReversePaymentCommand::NAME])->orderBy('created_at')->orderBy('id')->get()
        ->map(fn (object $card) => ['id' => $card->id, 'status' => $card->status, 'payload' => json_decode($card->payload, true)])->all());
    // Výsledek nástroje po založení karty: obecné „čeká“ a text karty, který skládá kód (review #1680 S1).
    $this->pending = fn (array $card): string => ProposeDecision::PENDING.' '.sprintf(CardInResult::ON_CARD, $card['payload']['text']);
    $this->reversed = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('payments')->whereNotNull('reversed_at')->pluck('id')->all());
    $this->state = fn (string $document): array => CompanyContext::run($this->scene->company->id, function () use ($document) {
        $loaded = DocumentDrafts::load($this->scene->company, $document);

        return [DocumentBilling::state($loaded, $this->scene->company->today()), DocumentBilling::outstanding($loaded)];
    });
});

afterEach(fn () => Turns::repairInserts());

it('„Novák to nezaplatil“: z volání je karta storna s datem platby, zákazníkem a dokladem, bez souhlasu se nic nestornuje; po souhlasu je doklad znovu k úhradě', function () {
    $document = ($this->invoice)(237500);
    $payment = ($this->pay)($document, 237500);

    [$paidOn, $customer, $number] = CompanyContext::run($this->scene->company->id, function () use ($document, $payment) {
        $loaded = DocumentDrafts::load($this->scene->company, $document);

        return [CarbonImmutable::parse((string) DB::table('payments')->where('id', $payment)->value('paid_on'))->format('j. n. Y'), RecordPaymentCommand::customer($loaded), IssuedPayment::of($loaded)->documentNumber];
    });
    expect($paidOn)->toMatch('/^\d{1,2}\. \d{1,2}\. 20\d\d$/');

    $model = ($this->reverse)('Novák to nakonec nezaplatil, spletl jsem se.', []);

    $cards = ($this->cards)();
    expect(($this->result)($model))->toBe([($this->pending)($cards[0]), false])
        ->and($cards)->toHaveCount(1)
        ->and($cards[0]['payload']['command']['input'])->toBe(['payment_id' => $payment])
        ->and($cards[0]['payload']['text'])->toBe("Stornovat platbu 2 375 Kč zaplacenou {$paidOn} ({$customer}, doklad {$number})? Doklad bude znovu k úhradě.")
        ->and(($this->reversed)())->toBe([])
        ->and(($this->state)($document))->toBe([BillingState::Paid, 0]);

    Proposals::answer($this->scene->company, $this->scene->workerId, $cards[0]['id'], ['decision' => 'approve']);
    Turns::drainEvents();

    $said = implode(' ', array_map(fn (array $entry) => json_encode($entry[1], JSON_UNESCAPED_UNICODE), TradesmanTurns::entries($this->scene)));
    expect($said)->toContain("Doklad {$number} je znovu k úhradě, zbývá zaplatit 2 375 Kč.");
    expect(($this->reversed)())->toBe([$payment])
        ->and(($this->state)($document))->toBe([BillingState::Payable, 237500]);
});

it('dvojí volání v tahu i nová zpráva o téže platbě: na řemeslníka čeká jedna karta storna', function () {
    $document = ($this->invoice)(237500);
    ($this->pay)($document, 100000);

    $model = ($this->reverse)('Tu tisícovku od Nováka zruš.', [], []);
    ($this->reverse)('Fakt, ta tisícovka nebyla.', []);

    expect(($this->result)($model, 1))->toBe([($this->pending)(($this->cards)()[0]), false])
        ->and(($this->cards)())->toHaveCount(1);
});

it('víc plateb: Bára dostane jejich výpis a zeptá se; s payment_id vznikne karta k té platbě', function () {
    $first = ($this->invoice)(237500);
    $second = ($this->invoice)(120000);
    $older = ($this->pay)($first, 100000);
    $newer = ($this->pay)($second, 50000);

    $asked = ($this->reverse)('Novák nezaplatil.', []);
    [$text, $error] = ($this->result)($asked);
    expect($error)->toBeTrue()
        ->and($text)->toStartWith(ReversalTarget::NOT_REVERSED)
        ->and($text)->toContain($older)->toContain($newer)->toContain('1 000 Kč')->toContain('500 Kč')
        ->and(($this->cards)())->toBe([]);

    // Test čas neposouvá (TimeTravel), takže paměť nástrojů dřívější tah nepřehraje; s pamětí to hlídá ToolMemoryMoneyTest.
    BlindFake::knows($newer, 'platba z výpisu v předchozí zprávě; přes paměť nástrojů ji fake bere v ToolMemoryMoneyTest');
    ($this->reverse)('Ta pětistovka.', ['payment_id' => $newer]);
    expect(array_map(fn (array $card) => $card['payload']['command']['input']['payment_id'], ($this->cards)()))->toBe([$newer]);
});

it('číslo dokladu zúží výběr na platby toho dokladu', function () {
    $first = ($this->invoice)(237500);
    $second = ($this->invoice)(120000);
    ($this->pay)($first, 100000);
    $wanted = ($this->pay)($second, 50000);
    $number = CompanyContext::run($this->scene->company->id, fn () => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $second))->documentNumber);

    ($this->reverse)('Platba k té druhé faktuře nebyla.', ['document_number' => $number]);

    expect(array_map(fn (array $card) => $card['payload']['command']['input']['payment_id'], ($this->cards)()))->toBe([$wanted]);
});

it('bez platné platby karta nevznikne: zakázka bez plateb i po schváleném stornu', function () {
    $document = ($this->invoice)(237500);
    $none = ($this->reverse)('Novák nezaplatil.', []);
    expect(($this->result)($none))->toBe([ReversalTarget::NONE, true]);

    ($this->pay)($document, 237500);
    ($this->reverse)('Novák to nezaplatil.', []);
    Proposals::answer($this->scene->company, $this->scene->workerId, ($this->cards)()[0]['id'], ['decision' => 'approve']);
    Turns::drainEvents();

    $again = ($this->reverse)('A stornuj to ještě jednou.', []);
    expect(($this->result)($again))->toBe([ReversalTarget::NONE, true])
        ->and(($this->cards)())->toHaveCount(1)
        ->and(($this->reversed)())->toHaveCount(1);
});

it('platba jiné zakázky ani jiné firmy kartu nezaloží (review #1438 L2)', function () {
    $document = ($this->invoice)(237500);
    $jobPayment = ($this->pay)($document, 100000);
    $otherJob = DocumentDrafts::job($this->scene->company);
    $other = DocumentDrafts::create($this->scene->company, job: $otherJob);
    CompanyActions::run($this->scene->company, new IssueDocumentContent($other, lumpSum: 50000));
    $otherJobPayment = ($this->pay)($other, 50000);
    $foreign = Companies::create('Dvořák');
    $foreignOwner = Companies::user();
    Companies::addMember($foreign, $foreignOwner);
    $foreignDocument = DocumentDrafts::create($foreign);
    CompanyActions::run($foreign, new IssueDocumentContent($foreignDocument, lumpSum: 50000));
    $foreignPayment = CompanyActions::run($foreign, new RecordManualPayment($foreignDocument, 50000), actor: Actor::tradesman($foreign->id, $foreignOwner->id))->data['payment_id'];

    BlindFake::knows($otherJobPayment, 'test chyby: id, které ve firmě není nebo model nemá odkud znát; nástroj ho má odmítnout');
    BlindFake::knows($foreignPayment, 'test chyby: id, které ve firmě není nebo model nemá odkud znát; nástroj ho má odmítnout');
    $model = ($this->reverse)('Stornuj tu platbu.', [], ['payment_id' => $otherJobPayment], ['payment_id' => $foreignPayment]);

    // Cizí a jiná platba dostanou tutéž větu až na ozvěnu id, výpis je jen ze zakázky ověřené ve firmě (review #1680 L2).
    [$otherText, $otherError] = ($this->result)($model, 1);
    [$foreignText, $foreignError] = ($this->result)($model, 2);
    $listing = explode('Platné platby na zakázce: ', $otherText)[1] ?? '';
    $listing = explode('. Zeptej se', $listing)[0];
    expect([$otherError, $foreignError])->toBe([true, true])
        ->and($otherText)->toBe(sprintf(ReversalTarget::GONE, $otherJobPayment, $listing))
        ->and($foreignText)->toBe(sprintf(ReversalTarget::GONE, $foreignPayment, $listing))
        ->and($listing)->toStartWith($jobPayment.': 1 000 Kč zaplaceno ')->not->toContain('500 Kč')
        ->and(array_map(fn (array $card) => $card['payload']['command']['input']['payment_id'], ($this->cards)()))->not->toContain($otherJobPayment, $foreignPayment)
        ->and(($this->cards)())->toHaveCount(1);
});

it('číslo dokladu, ke kterému platba není: Bára dostane výpis plateb zakázky (review #1438 L1)', function () {
    $document = ($this->invoice)(237500);
    $payment = ($this->pay)($document, 100000);

    $model = ($this->reverse)('Stornuj platbu k faktuře 2099000001.', ['document_number' => '2099000001']);

    [$text, $error] = ($this->result)($model);
    expect($error)->toBeTrue()
        ->and($text)->toContain($payment)->toContain('1 000 Kč')
        ->and(($this->cards)())->toBe([]);
});

it('storno je na kartě i s povolenou oblastí peníze (review #1438 L3)', function () {
    GrantedAreas::install(true);
    $document = ($this->invoice)(237500);
    ($this->pay)($document, 237500);

    $model = ($this->reverse)('Tu platbu zruš.', []);

    expect(($this->result)($model))->toBe([($this->pending)(($this->cards)()[0]), false])
        ->and(($this->cards)())->toHaveCount(1)
        ->and(($this->reversed)())->toBe([]);
});

it('dva uživatelé firmy, každý svou kartou na tutéž platbu: storno jednou, druhé schválení se odmítne bez zaseknutí (review #1438 B1)', function () {
    $document = ($this->invoice)(237500);
    $payment = ($this->pay)($document, 237500);
    $colleague = Companies::user();
    Companies::addMember($this->scene->company, $colleague);
    $other = new Appointments($this->scene->company, $colleague->id, $this->scene->customerId, $this->scene->jobId);

    ($this->reverse)('Novák nezaplatil, zruš to.', []);
    ($this->reverseIn)($other, 'Novákova platba nebyla, stornuj ji.', []);
    $cards = ($this->cards)();
    expect($cards)->toHaveCount(2);

    Proposals::answer($this->scene->company, $this->scene->workerId, $cards[0]['id'], ['decision' => 'approve']);
    Turns::drainEvents();
    Proposals::answer($this->scene->company, $colleague->id, $cards[1]['id'], ['decision' => 'approve']);
    Turns::drainEvents();

    $outcomes = CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereIn('id', [$cards[0]['id'], $cards[1]['id']])->orderBy('created_at')->orderBy('id')->pluck('outcome')->all());
    expect(($this->reversed)())->toBe([$payment])
        ->and(CompanyActions::events($this->scene->company, 'payment.reversed'))->toHaveCount(1)
        ->and($outcomes[0])->toBe('approved')
        ->and($outcomes[1])->toBe('failed')
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->where('id', $cards[1]['id'])->value('status')))->toBe('answered')
        ->and(CompanyContext::run($this->scene->company->id, fn () => DB::table('action_invocations')->where('command_type', ReversePayment::class)->orderBy('created_at')->get(['outcome', 'reason'])->map(fn (object $row) => [$row->outcome, $row->reason])->all()))->toBe([['ok', null], ['rejected', 'Platba už je stornovaná.']]);
});

it('payment_id má přednost před číslem dokladu: platba zakázky s číslem jiného dokladu dá kartu té platby (review #1680 L1)', function () {
    $first = ($this->invoice)(237500);
    $second = ($this->invoice)(120000);
    $wanted = ($this->pay)($first, 100000);
    ($this->pay)($second, 50000);
    $number = CompanyContext::run($this->scene->company->id, fn () => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $second))->documentNumber);
    BlindFake::knows($wanted, 'platba z výpisu v předchozí zprávě; test volá nástroj rovnou');

    $model = ($this->reverse)('Ta tisícovka nebyla.', ['payment_id' => $wanted, 'document_number' => $number]);

    expect(($this->result)($model)[1])->toBeFalse()
        ->and(array_map(fn (array $card) => $card['payload']['command']['input']['payment_id'], ($this->cards)()))->toBe([$wanted]);
});

it('prázdné payment_id u jediné platby je jako žádné: karta té platby, ne GONE (review #1680 L3)', function () {
    $payment = ($this->pay)(($this->invoice)(237500), 100000);

    $model = ($this->reverse)('Tu platbu zruš.', ['payment_id' => '']);

    expect(($this->result)($model)[1])->toBeFalse()
        ->and(array_map(fn (array $card) => $card['payload']['command']['input']['payment_id'], ($this->cards)()))->toBe([$payment]);
});

it('výsledek nese částku a datum platby, kterou model poslal, i když řemeslník myslel jinou (review #1680 S1)', function () {
    ($this->pay)(($this->invoice)(237500), 70000);
    $sent = ($this->pay)(($this->invoice)(237500), 180000);
    $paidOn = CompanyContext::run($this->scene->company->id, fn () => CarbonImmutable::parse((string) DB::table('payments')->where('id', $sent)->value('paid_on'))->format('j. n. Y'));
    BlindFake::knows($sent, 'platba z výpisu v předchozí zprávě; test volá nástroj rovnou');

    $model = ($this->reverse)('Tu sedmistovku.', ['payment_id' => $sent]);

    [$text, $error] = ($this->result)($model);
    expect($error)->toBeFalse()
        ->and($text)->toBe(($this->pending)(($this->cards)()[0]))
        ->and($text)->toContain("Stornovat platbu 1 800 Kč zaplacenou {$paidOn}")->not->toContain('700 Kč');
});

it('obnovený tah vrátí založenou kartu i s jejím textem, ne jen PENDING (review #1680 kolo 2 L1)', function () {
    $document = ($this->invoice)(237500);
    ($this->pay)($document, 100000);
    // Volání nástroje mimo tah s pevným klíčem: opakované volání je obnovený tah (vzor ProposeCreditNoteToolTest).
    $turn = new AssistantTurn((string) Str::uuid7(), $this->scene->company->id, AssistantMode::Tradesman, ConversationTurnSubject::NAME, $this->scene->workerId, null, (string) Str::uuid7(), 'test-1', CarbonImmutable::now());
    $run = new ToolRun($turn, TurnKey::call($turn->id, 1, 0), Actor::assistantFor($this->scene->company->id, $this->scene->workerId));
    $call = new ToolCall('call_restored', ReversePaymentTool::NAME, (string) json_encode(['job_id' => $this->job, 'document_number' => null, 'payment_id' => null]));

    $first = app(ReversePaymentTool::class)->run($call, $run);
    Turns::drainEvents();
    $again = app(ReversePaymentTool::class)->run($call, $run);
    Turns::drainEvents();

    $cards = ($this->cards)();
    expect($cards)->toHaveCount(1)
        ->and([$first->text, $first->isError])->toBe([($this->pending)($cards[0]), false])
        ->and([$again->text, $again->isError, $again->proposalId])->toBe([$first->text, false, $first->proposalId]);
});

it('neplatné payment_id s číslem jednoho ze dvou dokladů: GONE vypíše platby celé zakázky (review #1680 kolo 2 L2)', function () {
    $first = ($this->invoice)(237500);
    $second = ($this->invoice)(120000);
    $older = ($this->pay)($first, 100000);
    $newer = ($this->pay)($second, 50000);
    $number = CompanyContext::run($this->scene->company->id, fn () => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $second))->documentNumber);
    $missing = (string) Str::uuid7();
    BlindFake::knows($missing, 'test chyby: id, které ve firmě není; nástroj ho má odmítnout');

    $model = ($this->reverse)('Stornuj tu platbu k druhé faktuře.', ['payment_id' => $missing, 'document_number' => $number]);

    [$text, $error] = ($this->result)($model);
    expect($error)->toBeTrue()
        ->and($text)->toStartWith(explode('%s', ReversalTarget::GONE)[0].$missing)
        ->and($text)->toContain($older)->toContain($newer)->toContain('1 000 Kč')->toContain('500 Kč')
        ->and(($this->cards)())->toBe([]);
});
