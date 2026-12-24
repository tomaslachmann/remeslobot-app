<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Context\Dossier\OpenItems\Jobs\FinishedJobItems;
use App\Domain\Assistant\Tools\AssignDocumentToJob\AssignDocumentToJobTool;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\ProposeCreditNote\ProposeCreditNoteTool;
use App\Domain\Assistant\Tools\RecordPayment\RecordPaymentTool;
use App\Domain\Assistant\Tools\ResendDocument\ResendDocumentTool;
use App\Domain\Assistant\Tools\ReversePayment\ReversePaymentTool;
use App\Domain\Assistant\Tools\SearchRecords\SearchRecordsTool;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Events\CueSubject;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Job;
use App\Domain\Jobs\JobStatus;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Commands\ReversePayment\ReversePaymentCommand;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Conversations;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\GoldenDocuments;
use Tests\Support\Jobs;

/*
 * Nástroje Báry nad doklady vymazaného zákazníka (#297) přes šev tahu s fake modelem: pracuje jen s dokladem, který
 * řemeslník jmenoval číslem, a jen pro dobropis a platbu. Vystavení dobropisu zkouší `ProposeCreditNoteAfterErasureTest`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | platba, storno nebo dobropis bez čísla dokladu, i když má zákazník doklad jediný | rada zeptat se na číslo, žádné číslo z dokladů, nic nevznikne |
 * | číslo, které mezi jeho doklady není | totéž |
 * | hledání číslem a pak platba s číslem | karta platby, jméno vymazaného nikde |
 * | storno platby s číslem dokladu | karta storna |
 * | poslat doklad znovu | karta nevznikne, na kontakt se Bára neptá |
 * | přiřadit doklad k zakázce | rada, nic se nezmění |
 * | dokončená zakázka vymazaného ve složce | nic, ani „bez dokladu“ |
 */
uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    $this->scene = Appointments::scene();
    $company = $this->scene->company;
    $this->job = DocumentDrafts::job($company);
    $this->person = CompanyContext::run($company->id, fn () => (string) Job::query()->findOrFail($this->job)->customer_person_id);
    $this->invoice = DocumentDrafts::create($company, job: $this->job);
    GoldenDocuments::issue($company, $this->invoice, CreditNotes::INVOICE);
    foreach ([$this->job, $this->person, $this->invoice] as $known) {
        BlindFake::knows($known, 'z přípravy testu; v rozhovoru ho Bára má z hledání číslem dokladu, test ten krok vynechává');
    }
    $this->asApp = Actor::tradesman($company->id, $this->scene->workerId);
    $this->erase = function (): void {
        expect(CompanyActions::run($this->scene->company, new ErasePerson($this->person), actor: $this->asApp)->ok())->toBeTrue();
        Turns::drainEvents();
    };
    // Řemeslník napíše větu a Bára zavolá nástroje po sobě; vrátí výsledky [text, chyba].
    $this->say = function (string $said, array ...$calls): array {
        $replies = array_map(fn (array $call, int $i) => Reply::withToolCall($call[0], $call[1], id: "call_erased_{$i}"), $calls, array_keys($calls));
        $model = FakeModel::swap([...$replies, Reply::withText('Hotovo.')]);
        Conversations::append($this->scene->tradesman(), $this->scene->workerId, 'text_user', ['text' => $said]);
        TradesmanTurns::run($this->scene);
        Turns::drainEvents();

        return array_map(fn (array $result) => [explode("\n\nV tomto tahu", $result[0])[0], $result[1]], ReplyTurns::results($model));
    };
    $this->cards = fn (): array => CompanyContext::run($this->scene->company->id, fn () => DB::table('proposals')->whereRaw("payload->'command' is not null")->pluck('payload')->all());
    $this->payment = [RecordPaymentTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'amount' => null, 'another_instalment' => false]];
    $this->reversal = [ReversePaymentTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'payment_id' => null]];
    $this->credit = [ProposeCreditNoteTool::NAME, ['job_id' => $this->job, 'document_number' => null, 'corrections' => null, 'reason' => CreditNotes::REASON]];
});

afterEach(fn () => Turns::repairInserts());

it('bez čísla dokladu nebo s cizím číslem Bára k dokladům vymazaného nic neudělá a čísla nedostane', function (string $tool, ?string $number) {
    ($this->erase)();
    [$name, $input] = $this->{$tool};

    expect(($this->say)('Vyřiď to u té staré zakázky.', [$name, [...$input, 'document_number' => $number]]))->toBe([[JobDocumentChoice::ERASED, true]])
        ->and(($this->cards)())->toBe([]);
})->with(['platba' => 'payment', 'storno' => 'reversal', 'dobropis' => 'credit'])->with(['bez čísla' => [null], 'neznámé číslo' => ['2026000099']]);

it('totéž přes person_id vymazaného', function () {
    ($this->erase)();

    expect(($this->say)('Zaplatil.', [RecordPaymentTool::NAME, [...$this->payment[1], 'job_id' => null, 'person_id' => $this->person]]))->toBe([[JobDocumentChoice::ERASED, true]]);
});

it('řemeslník řekne číslo: Bára doklad najde, navrhne platbu a jméno vymazaného nikde není', function () {
    ($this->erase)();

    [[$found], [$paid, $error]] = ($this->say)('Faktura 2026000001 je zaplacená.',
        [SearchRecordsTool::NAME, ['query' => '2026000001', 'kinds' => ['invoices']]],
        [$this->payment[0], [...$this->payment[1], 'document_number' => '2026000001']]);
    $cards = ($this->cards)();

    expect($found)->toContain($this->invoice)->not->toContain('Novák')
        ->and($error)->toBeFalse()
        ->and($paid)->toContain('k dokladu 2026000001')->not->toContain('Novák')
        ->and($cards)->toHaveCount(1)
        ->and($cards[0])->toContain(RecordPaymentCommand::NAME)->toContain($this->invoice)->not->toContain('Nov');
});

it('storno platby s číslem dokladu vymazaného: karta storna', function () {
    expect(CompanyActions::run($this->scene->company, new RecordManualPayment($this->invoice, 100000), actor: $this->asApp)->ok())->toBeTrue();
    ($this->erase)();

    [[, $error]] = ($this->say)('Platba k 2026000001 nepřišla.', [$this->reversal[0], [...$this->reversal[1], 'document_number' => '2026000001']]);
    $cards = ($this->cards)();

    expect($error)->toBeFalse()->and($cards)->toHaveCount(1)
        ->and($cards[0])->toContain(ReversePaymentCommand::NAME)->not->toContain('Nov');
});

it('doklad vymazaného znovu poslat nejde a na kontakt se Bára neptá', function () {
    ($this->erase)();

    expect(($this->say)('Pošli mu ji znovu.', [ResendDocumentTool::NAME, ['document_id' => $this->invoice]]))->toBe([[ResendDocumentTool::ERASED, false]])
        ->and(($this->cards)())->toBe([]);
});

it('doklad vymazaného Bára k zakázce nepřiřadí', function () {
    $second = Jobs::create($this->scene->company, $this->person, 'Koupelna');
    BlindFake::knows($second, 'druhá zakázka z přípravy testu');
    ($this->erase)();

    expect(($this->say)('Přiřaď ji ke koupelně.', [AssignDocumentToJobTool::NAME, ['job_id' => $second, 'document_number' => '2026000001']]))->toBe([[AssignDocumentToJobTool::ERASED, true]])
        ->and(DocumentDrafts::load($this->scene->company, $this->invoice)->job_id)->toBe($this->job);
});

it('dokončená zakázka vymazaného ve složce není, ani jako zakázka bez dokladu', function () {
    $company = $this->scene->company;
    expect(Jobs::run($company, new OverrideJobStatus($this->job, JobStatus::Completed, Jobs::load($company, $this->job)->version))->ok())->toBeTrue();
    $finished = fn (): ?array => Dossiers::of($company, CueSubject::JOB, $this->job)['open_items'][FinishedJobItems::NAME] ?? null;
    expect($finished())->toHaveCount(1);

    ($this->erase)();

    expect($finished())->toBeNull();
});
