<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\AssignDocumentToJob\AssignDocumentToJobTool;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;

/*
 * Přiřazení faktury bez zakázky k zakázce (#1882) přes šev tahu s fake modelem: Bára zavolá `assign_document_to_job`
 * se zakázkou z hledání a nástroj vybere doklad jejího zákazníka bez zakázky. Že model pozná, kterou zakázku řemeslník
 * myslí, měří eval.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | „přiřaď ji ke koupelně“, zákazník má jedinou fakturu bez zakázky | doklad je u zakázky, Bára dostane jeho číslo |
 * | dvě faktury bez zakázky, bez čísla | Bára se doptá s oběma čísly, nic se nezmění; s číslem se přiřadí ta |
 * | faktura s vystaveným dobropisem bez zakázky | dobropis kandidát není, přiřadí se faktura a dobropis jde s ní |
 * | zákazník zakázky nemá doklad bez zakázky (faktura je u zakázky) | rada, nic se nezmění |
 * | neznámé `job_id` | rada najít zakázku, nic se nezmění |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $this->job = DocumentDrafts::job($this->scene->company);
    $this->person = CompanyContext::run($this->scene->company->id, fn () => (string) Job::query()->findOrFail($this->job)->customer_person_id);
    $this->bathroom = Jobs::create($this->scene->company, $this->person, 'Koupelna');
    BlindFake::knows($this->bathroom, 'zakázka z přípravy testu; v rozhovoru ji Bára má z hledání, test ten krok vynechává');
    Turns::drainEvents();

    // Vystavená faktura u zakázky scény, s `$moved` přesunutá na jejího zákazníka bez zakázky.
    $this->invoice = function (bool $moved = true): string {
        $id = DocumentDrafts::create($this->scene->company, job: $this->job);
        expect(CompanyActions::run($this->scene->company, new IssueDocumentContent($id, lumpSum: 100000))->ok())->toBeTrue();
        if ($moved) {
            PersonDocuments::move($this->scene->company, $id, $this->person);
        }

        return $id;
    };
    $this->number = fn (string $document): string => CompanyContext::run($this->scene->company->id, fn () => IssuedPayment::of(DocumentDrafts::load($this->scene->company, $document))->documentNumber);
    $this->jobOf = fn (string $document): ?string => DocumentDrafts::load($this->scene->company, $document)->job_id;
    // Řemeslník napíše `$said` a Bára zavolá nástroj se vstupem `$input`; vrátí výsledek nástroje [text, chyba].
    $this->say = function (string $said, array $input): array {
        $model = FakeModel::swap([Reply::withToolCall(AssignDocumentToJobTool::NAME, ['job_id' => $this->bathroom, 'document_number' => null, ...$input], id: 'call_assign'), Reply::withText('Hotovo.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $said]);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();
        [$text, $error] = ReplyTurns::results($model)[0];

        return [explode("\n\nV tomto tahu", $text)[0], $error];
    };
});

afterEach(fn () => Turns::repairInserts());

it('„přiřaď ji ke koupelně“ a zákazník má jedinou fakturu bez zakázky: doklad je u zakázky', function () {
    $invoice = ($this->invoice)();

    expect(($this->say)('Přiřaď ji ke koupelně.', []))->toBe([sprintf(AssignDocumentToJobTool::ASSIGNED, ($this->number)($invoice), $this->bathroom), false])
        ->and(($this->jobOf)($invoice))->toBe($this->bathroom);
});

it('dvě faktury bez zakázky: Bára se doptá s oběma čísly a nic se nezmění; s číslem se přiřadí ta', function () {
    $first = ($this->invoice)();
    $second = ($this->invoice)();

    expect(($this->say)('Přiřaď ji ke koupelně.', []))->toBe([sprintf(AssignDocumentToJobTool::WHICH, ($this->number)($first).', '.($this->number)($second)), true])
        ->and([($this->jobOf)($first), ($this->jobOf)($second)])->toBe([null, null]);

    ($this->say)('Tu druhou.', ['document_number' => ($this->number)($second)]);

    expect([($this->jobOf)($first), ($this->jobOf)($second)])->toBe([null, $this->bathroom]);
});

it('faktura s vystaveným dobropisem: dobropis kandidát není, přiřadí se faktura a dobropis jde s ní', function () {
    $invoice = ($this->invoice)(false);
    $creditNote = DocumentDrafts::create($this->scene->company, CreditNoteType::NAME, $this->job, $invoice);
    expect(CompanyActions::run($this->scene->company, new IssueDocumentContent($creditNote, lumpSum: 50000))->ok())->toBeTrue();
    PersonDocuments::move($this->scene->company, $invoice, $this->person);
    PersonDocuments::move($this->scene->company, $creditNote, $this->person);

    expect(($this->say)('Přiřaď ji ke koupelně.', []))->toBe([sprintf(AssignDocumentToJobTool::ASSIGNED, ($this->number)($invoice), $this->bathroom), false])
        ->and([($this->jobOf)($invoice), ($this->jobOf)($creditNote)])->toBe([$this->bathroom, $this->bathroom]);
});

it('bez dokladu bez zakázky nebo s neznámou zakázkou: rada a nic se nezmění', function () {
    $atJob = ($this->invoice)(false);
    $unknown = (string) Str::uuid7();
    BlindFake::knows($unknown, 'neexistující zakázka z přípravy testu');

    expect(($this->say)('Přiřaď ji ke koupelně.', []))->toBe([AssignDocumentToJobTool::NONE, true])
        ->and(($this->say)('Přiřaď ji ke koupelně.', ['job_id' => $unknown]))->toBe([AssignDocumentToJobTool::NO_JOB, true])
        ->and(($this->jobOf)($atJob))->toBe($this->job);
});
