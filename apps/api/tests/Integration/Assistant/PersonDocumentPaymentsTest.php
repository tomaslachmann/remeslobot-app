<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\ProposeCreditNote\CreditNoteTarget;
use App\Domain\Assistant\Tools\ProposeCreditNote\ProposeCreditNoteTool;
use App\Domain\Assistant\Tools\RecordPayment\PaymentTarget;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\ReversePayment\ReversalTarget;
use App\Domain\Assistant\Tools\ReversePayment\ReversePaymentTool;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Commands\ReversePayment\ReversePaymentCommand;
use App\Support\Tenancy\CompanyContext;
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
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\People;
use Tests\Support\Risk\GrantedAreas;

/*
 * Platba a storno u dokladu bez zakázky (#1904, ADR 0002) přes šev tahu s fake modelem: Bára zavolá `record_payment`
 * nebo `reverse_payment` s `person_id` zákazníka místo `job_id` a nástroj projde všechny jeho doklady
 * (`CustomerDocuments`), i ty u jeho zakázek. Že model pozná, kdo zaplatil, měří eval.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „Novák zaplatil“, Novák má jedinou otevřenou fakturu bez zakázky | karta platby na ni |
 * | zákazník má fakturu u zakázky i bez zakázky | Bára se doptá, kterou (`WHICH` s oběma čísly), karta nevznikne |
 * | storno platby na faktuře bez zakázky | najde ji přes zákazníka, karta storna |
 * | bez `job_id` i `person_id`, nebo člověk jiné firmy | rada poslat zakázku nebo zákazníka, nic nevznikne |
 * | oblast peníze povolená jen pro zákazníka dokladu | karta: ruční platbu dohoda nepovolí |
 * | `job_id` cizí zakázky a `person_id` jiného zákazníka, dohoda jen pro `person_id` | karta na doklad zakázky: `job_id` má přednost |
 * | neznámé `job_id` a `person_id` s otevřenou fakturou | `NO_JOB`, ne přechod na zákazníka, nic nevznikne |
 * | `job_id` a dohoda jen pro zákazníka té zakázky | karta: ruční platbu dohoda nepovolí |
 * | `person_id` zákazníka bez dokladu, doklad má jiný | rada bez věty o dokladu bez zakázky, nic nevznikne |
 * | storno s `payment_id` platby jiného zákazníka | `GONE` |
 * | rada „doklad tu není“ u zakázky | nese větu o dokladu bez zakázky, u zákazníka ji nenese |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    // Zákazník scény ze SMS nemá jméno a doklad bez jména odběratele nejde vystavit.
    $this->job = DocumentDrafts::job($this->scene->company);
    $this->person = CompanyContext::run($this->scene->company->id, fn () => (string) Job::query()->findOrFail($this->job)->customer_person_id);
    BlindFake::knows($this->person, 'zákazník z přípravy testu; v rozhovoru ho Bára má z hledání, test ten krok vynechává');
    Turns::drainEvents();

    // Vystavená faktura na `$payable` haléřů u zakázky scény, s `$moved` přesunutá na jejího zákazníka bez zakázky.
    $this->invoice = function (int $payable, bool $moved, ?string $job = null): string {
        $id = DocumentDrafts::create($this->scene->company, job: $job ?? $this->job);
        $result = CompanyActions::run($this->scene->company, new IssueDocumentContent($id, lumpSum: $payable));
        expect($result->ok())->toBeTrue((string) $result->reason);
        if ($moved) {
            PersonDocuments::move($this->scene->company, $id, $this->person);
        }

        return $id;
    };
    $this->number = fn (string $document): string => CompanyContext::run($this->scene->company->id, fn () => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $document))->documentNumber);
    // Řemeslník napíše `$said` a Bára zavolá `$tool` se vstupem `$input`; vrátí výsledek nástroje [text, chyba].
    $this->say = function (string $said, string $tool, array $input): array {
        $model = FakeModel::swap([Reply::withToolCall($tool, $input, id: 'call_person_doc'), Reply::withText('Hotovo.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $said]);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
    // Druhý zákazník (Y) se zakázkou a jeho vystavená faktura; vrátí [id zakázky, id zákazníka, id faktury].
    $this->other = function (int $payable): array {
        $job = DocumentDrafts::job($this->scene->company);
        $person = CompanyContext::run($this->scene->company->id, fn () => (string) Job::query()->findOrFail($job)->customer_person_id);
        BlindFake::knows($person, 'druhý zákazník z přípravy testu');
        BlindFake::knows($job, 'zakázka druhého zákazníka z přípravy testu');
        Turns::drainEvents();

        return [$job, $person, ($this->invoice)($payable, false, $job)];
    };
    $this->pay = fn (string $said, array $input): array => ($this->say)($said, RecordPaymentTool::NAME, ['job_id' => null, 'person_id' => $this->person, 'document_number' => null, 'amount' => null, 'another_instalment' => false, ...$input]);
    $this->cards = fn (string $command): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command'->>'type' = ?", [$command])->get()
        ->map(fn (object $card) => json_decode($card->payload, true)['command']['input'])->all());
    $this->payments = fn (): int => CompanyContext::run($this->scene->company->id, fn () => DB::table('payments')->count());
});

afterEach(fn () => Turns::repairInserts());

it('„Novák zaplatil“ a jediná otevřená faktura je bez zakázky: karta platby na ni', function () {
    $invoice = ($this->invoice)(237500, true);

    [$text, $error] = ($this->pay)('Novák zaplatil.', []);

    expect($error)->toBeFalse()
        ->and($text)->toContain('Zapsat platbu 2 375 Kč od ')->toContain('k dokladu '.($this->number)($invoice))
        ->and(array_column(($this->cards)(RecordPaymentCommand::NAME), 'document_id'))->toBe([$invoice])
        ->and(($this->payments)())->toBe(0);
});

it('faktura u zakázky i bez zakázky: Bára se doptá, kterou; s číslem vznikne karta k té', function () {
    $atJob = ($this->invoice)(237500, false);
    $atPerson = ($this->invoice)(50000, true);
    $listed = sprintf('%s (zbývá 2 375 Kč), %s (zbývá 500 Kč)', ($this->number)($atJob), ($this->number)($atPerson));

    expect(($this->pay)('Novák zaplatil.', []))->toBe([sprintf(PaymentTarget::WHICH, $listed), true])
        ->and(($this->cards)(RecordPaymentCommand::NAME))->toBe([]);

    ($this->pay)('Ten za pětistovku.', ['document_number' => ($this->number)($atPerson)]);

    expect(array_column(($this->cards)(RecordPaymentCommand::NAME), 'document_id'))->toBe([$atPerson]);
});

it('storno platby na faktuře bez zakázky: platba se najde přes zákazníka a vznikne karta storna', function () {
    $invoice = ($this->invoice)(237500, true);
    $paid = CompanyActions::run($this->scene->company, new RecordManualPayment($invoice, 100000), actor: Actor::tradesman($this->scene->company->id, $this->scene->workerId));
    expect($paid->ok())->toBeTrue((string) $paid->reason);
    $payment = CompanyContext::run($this->scene->company->id, fn () => (string) DB::table('payment_allocations')->where('document_id', $invoice)->value('payment_id'));

    [, $error] = ($this->say)('Novák to nezaplatil, spletl jsem se.', ReversePaymentTool::NAME, ['job_id' => null, 'person_id' => $this->person, 'document_number' => null, 'payment_id' => null]);

    expect($error)->toBeFalse()
        ->and(($this->cards)(ReversePaymentCommand::NAME))->toBe([['payment_id' => $payment]]);
});

it('bez zakázky i bez zákazníka, nebo se zákazníkem jiné firmy: platba ani storno nic nezaloží a Bára dostane radu', function (bool $foreign) {
    ($this->invoice)(237500, true);
    $person = $foreign ? People::create(Companies::create('Malíři'), 'Jan Novák', '+420777100302') : null;
    if ($person !== null) {
        BlindFake::knows($person, 'člověk cizí firmy z přípravy testu');
    }

    expect(($this->pay)('Novák zaplatil.', ['person_id' => $person]))->toBe([PaymentTarget::NO_OWNER, true])
        ->and(($this->say)('Novák to nezaplatil.', ReversePaymentTool::NAME, ['job_id' => null, 'person_id' => $person, 'document_number' => null, 'payment_id' => null]))->toBe([ReversalTarget::NO_OWNER, true])
        ->and(($this->cards)(RecordPaymentCommand::NAME))->toBe([])
        ->and(($this->payments)())->toBe(0);
})->with(['nikdo' => [false], 'cizí firma' => [true]]);

it('oblast peníze povolená jen pro zákazníka dokladu: platba na fakturu bez zakázky je dál karta', function () {
    GrantedAreas::install(true, onlyFor: $this->person, onlyType: RecordManualPayment::class);
    $document = ($this->invoice)(237500, true);

    ($this->pay)('Novák zaplatil.', []);

    expect(array_column(($this->cards)(RecordPaymentCommand::NAME), 'document_id'))->toBe([$document])
        ->and(($this->payments)())->toBe(0);
});

it('job_id má přednost před person_id: dohoda jen pro person_id strop neprolomí, na doklad zakázky vznikne karta', function () {
    [$job, , $other] = ($this->other)(50000);
    ($this->invoice)(237500, true);
    GrantedAreas::install(true, onlyFor: $this->person, onlyType: RecordManualPayment::class);

    ($this->pay)('Platba k zakázce.', ['job_id' => $job]);

    expect(array_column(($this->cards)(RecordPaymentCommand::NAME), 'document_id'))->toBe([$other])
        ->and(($this->payments)())->toBe(0);
});

it('job_id a dohoda jen pro zákazníka té zakázky: platba je dál karta', function () {
    [$job, $customer, $document] = ($this->other)(50000);
    GrantedAreas::install(true, onlyFor: $customer, onlyType: RecordManualPayment::class);

    ($this->pay)('Platba k zakázce.', ['job_id' => $job, 'person_id' => null]);

    expect(array_column(($this->cards)(RecordPaymentCommand::NAME), 'document_id'))->toBe([$document])
        ->and(($this->payments)())->toBe(0);
});

it('person_id zákazníka bez dokladu, doklad má jiný: rada bez věty o dokladu bez zakázky, žádná karta ani platba', function () {
    ($this->other)(50000);

    expect(($this->pay)('Novák zaplatil.', []))->toBe([PaymentTarget::NO_DOCUMENT, true])
        ->and(($this->say)('Novák nezaplatil.', ReversePaymentTool::NAME, ['job_id' => null, 'person_id' => $this->person, 'document_number' => null, 'payment_id' => null]))->toBe([ReversalTarget::NONE, true])
        ->and(($this->say)('Oprava faktury.', ProposeCreditNoteTool::NAME, ['job_id' => null, 'person_id' => $this->person, 'document_number' => null, 'corrections' => null, 'reason' => 'oprava']))->toBe([CreditNoteTarget::NO_INVOICE, true])
        ->and(($this->cards)(RecordPaymentCommand::NAME))->toBe([])
        ->and(($this->payments)())->toBe(0);
});

it('rada „doklad tu není“ u zakázky pošle model k zákazníkovi dokladu bez zakázky', function () {
    $job = DocumentDrafts::job($this->scene->company);
    BlindFake::knows($job, 'zakázka bez dokladu z přípravy testu');
    Turns::drainEvents();
    $reverse = ['person_id' => null, 'document_number' => null, 'payment_id' => null];

    expect(($this->pay)('Novák zaplatil.', ['job_id' => $job, 'person_id' => null]))->toBe([PaymentTarget::NO_DOCUMENT.JobDocumentChoice::PERSON_HINT, true])
        ->and(($this->say)('Novák nezaplatil.', ReversePaymentTool::NAME, ['job_id' => $job, ...$reverse]))->toBe([ReversalTarget::NONE.JobDocumentChoice::PERSON_HINT, true])
        ->and(($this->say)('Oprava faktury.', ProposeCreditNoteTool::NAME, ['job_id' => $job, 'person_id' => null, 'document_number' => null, 'corrections' => null, 'reason' => 'oprava']))->toBe([CreditNoteTarget::NO_INVOICE.JobDocumentChoice::PERSON_HINT, true]);
});

it('storno s person_id a payment_id platby jiného zákazníka: GONE, výpis jen plateb zákazníka z person_id', function () {
    [, , $other] = ($this->other)(50000);
    $mine = ($this->invoice)(237500, true);
    $actor = Actor::tradesman($this->scene->company->id, $this->scene->workerId);
    foreach ([$other, $mine] as $document) {
        $paid = CompanyActions::run($this->scene->company, new RecordManualPayment($document, 10000), actor: $actor);
        expect($paid->ok())->toBeTrue((string) $paid->reason);
    }
    $foreign = CompanyContext::run($this->scene->company->id, fn () => (string) DB::table('payment_allocations')->where('document_id', $other)->value('payment_id'));
    BlindFake::knows($foreign, 'platba jiného zákazníka z přípravy testu; model ji v testu nezná z výpisu');
    $own = CompanyContext::run($this->scene->company->id, fn () => (string) DB::table('payment_allocations')->where('document_id', $mine)->value('payment_id'));

    [$text, $error] = ($this->say)('Stornuj tu platbu.', ReversePaymentTool::NAME, ['job_id' => null, 'person_id' => $this->person, 'document_number' => null, 'payment_id' => $foreign]);

    expect($error)->toBeTrue()
        ->and($text)->toStartWith(sprintf('Storno se nenavrhlo: platba %s mezi platnými platbami není', $foreign))->toContain($own)->not->toContain($foreign.':')
        ->and(($this->cards)(ReversePaymentCommand::NAME))->toBe([]);
});

it('neznámé job_id i s person_id: NO_JOB, žádný přechod na zákazníka, nic nevznikne', function () {
    ($this->invoice)(237500, true);
    $unknown = (string) Str::uuid7();
    BlindFake::knows($unknown, 'neexistující zakázka z přípravy testu');

    expect(($this->pay)('Novák zaplatil.', ['job_id' => $unknown]))->toBe([PaymentTarget::NO_JOB, true])
        ->and(($this->cards)(RecordPaymentCommand::NAME))->toBe([])
        ->and(($this->payments)())->toBe(0);
});
