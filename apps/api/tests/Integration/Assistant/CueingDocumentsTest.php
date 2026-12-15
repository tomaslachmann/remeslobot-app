<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Documents\Events\DocumentIssued;
use App\Domain\Documents\Events\PaymentRecorded;
use App\Domain\Documents\Events\PaymentReversed;
use App\Domain\Events\Cueing;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\StoredEvent;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\Proposals;

/*
 * Podněty z dokladů a plateb (#1518, story #1516): vystavení dokladu, zapsaná a stornovaná platba budí myšlení nad zakázkou
 * dokladu. Co s podnětem udělá, rozhoduje parťák; kód jen budí. Podnět míří vždy na zakázku, ne do místnosti.
 *
 * | Událost | Podnět |
 * |---|---|
 * | faktura vystavená | nad zakázkou dokladu |
 * | dobropis vystavený | nad zakázkou opravované faktury (dobropis ji nese) |
 * | platba zapsaná | nad zakázkou dokladu |
 * | platba stornovaná | nad zakázkou dokladu |
 * | doklad jen na člověka (bez zakázky) | žádný |
 * | zakázka jiné firmy | žádný |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Queue::fake([RunAssistantTurn::class]);
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    $this->job = DocumentDrafts::job($this->company);
    // Konzument čte od okamžiku, kdy se poprvé spustí (`StartFrom::Now`); dřívější události už nevidí.
    app(EventConsumers::class)->run();
});

/** Vystavená faktura na `$payable` haléřů; vrátí její ID. */
function documentCueInvoice(Company $company, string $job, int $payable = 1240000): string
{
    $id = DocumentDrafts::create($company, job: $job);
    expect(CompanyActions::run($company, new IssueDocumentContent($id, lumpSum: $payable))->ok())->toBeTrue();

    return $id;
}

/** Konzumenti dvakrát, jako u ostatních podnětů; vrátí podněty z dokladů a plateb ve tvaru [druh subjektu, subjekt, druh podnětu, typ události] podle vzniku. */
function documentCues(Company $company): array
{
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    return CompanyContext::run($company->id, fn () => AssistantCue::query()->where('kind', CueKind::Event)->orderBy('created_at')->get()
        ->map(fn (AssistantCue $cue) => [$cue->subject_type, $cue->subject_id, $cue->kind, (string) DB::table('domain_events')->where('id', $cue->source_ref)->value('type')])
        ->filter(fn (array $cue) => str_starts_with($cue[3], 'document.') || str_starts_with($cue[3], 'payment.'))->values()->all());
}

it('vystavená faktura, zapsaná platba a storno platby budí myšlení nad zakázkou dokladu', function () {
    $invoice = documentCueInvoice($this->company, $this->job);
    $tradesman = Actor::tradesman($this->company->id, $this->owner->id);
    $paid = CompanyActions::run($this->company, new RecordManualPayment($invoice, 500000), actor: $tradesman);
    CompanyActions::run($this->company, new ReversePayment($paid->data['payment_id']), actor: $tradesman);

    expect(documentCues($this->company))->toBe([
        ['job', $this->job, CueKind::Event, 'document.issued'],
        ['job', $this->job, CueKind::Event, 'payment.recorded'],
        ['job', $this->job, CueKind::Event, 'payment.reversed'],
    ]);
});

it('vystavený dobropis budí myšlení nad zakázkou opravované faktury', function () {
    $invoice = CreditNotes::invoice($this->company);
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000)->ok())->toBeTrue();
    $job = (string) DocumentDrafts::load($this->company, $invoice)->job_id;

    // První podnět je z vystavení faktury, druhý z dobropisu; oba míří na tutéž zakázku.
    expect(documentCues($this->company))->toBe([['job', $job, CueKind::Event, 'document.issued'], ['job', $job, CueKind::Event, 'document.issued']]);
});

it('doklad bez zakázky (jen na člověka) podnět nezaloží', function () {
    $invoice = documentCueInvoice($this->company, $this->job);
    $person = CompanyContext::run($this->company->id, fn () => (string) Jobs::load($this->company, $this->job)->customer_person_id);
    PersonDocuments::move($this->company, $invoice, $person);
    $before = count(documentCues($this->company));
    expect($before)->toBe(1);
    CompanyActions::run($this->company, new RecordManualPayment($invoice, 500000), actor: Actor::tradesman($this->company->id, $this->owner->id));

    expect(documentCues($this->company))->toHaveCount($before);
});

it('typy dokladových událostí jsou podnět, zakázka jiné firmy podnět nemá', function (Cueing $type) {
    [$a, $b] = Companies::two();
    $own = DocumentDrafts::job($a);
    $other = DocumentDrafts::job($b);
    $cue = fn (?string $job) => CompanyContext::run($a->id, fn () => $type->cueSubject(new StoredEvent(
        (string) Str::uuid7(), $a->id, 1, $type->name(), 1, $type->aggregate(), (string) Str::uuid7(), 'system', null,
        (string) Str::uuid7(), CarbonImmutable::now(), LocalDate::fromString('2026-11-09'), ['job_id' => $job, 'person_id' => null],
    )));

    expect([$cue($own)?->type, $cue($own)?->id])->toBe(['job', $own])
        ->and($cue($other))->toBeNull()
        ->and($cue(null))->toBeNull();
})->with([
    'document.issued' => [fn () => new DocumentIssued],
    'payment.recorded' => [fn () => new PaymentRecorded],
    'payment.reversed' => [fn () => new PaymentReversed],
]);
