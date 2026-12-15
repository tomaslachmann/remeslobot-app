<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Context\Dossier\OpenItems\Documents\DocumentItems;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\InvoiceOverdue\InvoiceOverdueCues;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\Proposals;

/*
 * Podnět „faktura přešla do splatnosti“ (#1519, story #1516): při vystavení faktury vznikne nad zakázkou odložený podnět
 * `timer` v den po splatnosti ráno v pásmu firmy (ranní porada, bez dohody 7:00). Kód jen budí; kdy a jak se ozvat,
 * rozhodne parťák nad složkou. Faktura je vystavená 5. 11. 2026 se splatností 19. 11., podnět je na 20. 11. v 7:00.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | faktura se splatností 19. 11. | podnět `timer` 20. 11. v 7:00 pásma firmy, nad zakázkou |
 * | platba zapsaná před probuzením | podnět je, složka bez dokladu (mlčení) |
 * | druhé zpracování téže události | jeden podnět |
 * | dobropis | žádný další podnět |
 * | doklad bez zakázky (jen na člověka) | žádný podnět |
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
    // Konzument čte od okamžiku, kdy se poprvé spustí (`StartFrom::Now`).
    app(EventConsumers::class)->run();
});

/** Vystavená faktura na 12 400 Kč u zakázky `$job`; vrátí její ID. */
function overdueCueInvoice(Company $company, string $job): string
{
    $id = DocumentDrafts::create($company, job: $job);
    expect(CompanyActions::run($company, new IssueDocumentContent($id, lumpSum: 1240000))->ok())->toBeTrue();

    return $id;
}

/** Podněty „po splatnosti“ ve tvaru [subjekt, druh, zdroj, čas, den firmy]; konzumenti běží dvakrát. */
function overdueCues(Company $company): array
{
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();

    return CompanyContext::run($company->id, fn () => AssistantCue::query()->where('source_ref', 'like', 'document:%:overdue')->orderBy('created_at')->get()
        ->map(fn (AssistantCue $cue) => [$cue->subject_type.':'.$cue->subject_id, $cue->kind, $cue->source_ref, $cue->due_at->toIso8601ZuluString(), $cue->local_date])->all());
}

it('faktura se splatností 19. 11. založí podnět timer nad zakázkou na 20. 11. v 7:00 pásma firmy', function () {
    $invoice = overdueCueInvoice($this->company, $this->job);

    expect(overdueCues($this->company))->toBe([
        ["job:{$this->job}", CueKind::Timer, InvoiceOverdueCues::sourceRef($invoice), '2026-11-20T06:00:00Z', '2026-11-20'],
    ]);
});

it('platba zapsaná před probuzením podnět nezruší, složka už doklad nenese', function () {
    $invoice = overdueCueInvoice($this->company, $this->job);
    expect(overdueCues($this->company))->toHaveCount(1);
    expect(CompanyActions::run($this->company, new RecordManualPayment($invoice), actor: Actor::tradesman($this->company->id, $this->owner->id))->ok())->toBeTrue();

    $items = Dossiers::of($this->company, 'job', $this->job, Appointments::at('2026-11-20 07:00'))['open_items'][DocumentItems::NAME] ?? null;
    expect($items)->toBeNull();
});

it('druhé zpracování téže události podnět nezdvojí', function () {
    overdueCueInvoice($this->company, $this->job);
    expect(overdueCues($this->company))->toHaveCount(1);

    // Tentýž konzument dostane tutéž událost podruhé (po pádu se posun kurzoru vrátí).
    CompanyContext::run($this->company->id, function () {
        $eventId = (string) DB::table('domain_events')->where('type', 'document.issued')->value('id');
        app(InvoiceOverdueCues::class)->handle(app(EventLog::class)->findById($eventId));
    });

    expect(overdueCues($this->company))->toHaveCount(1);
});

it('dobropis další podnět nezaloží', function () {
    $invoice = CreditNotes::invoice($this->company);
    expect(CreditNotes::issue($this->company, $invoice, [CreditNotes::quantity(2, '1')], -65000)->ok())->toBeTrue();

    expect(overdueCues($this->company))->toHaveCount(1)
        ->and(overdueCues($this->company)[0][2])->toBe(InvoiceOverdueCues::sourceRef($invoice));
});

it('doklad bez zakázky, jen na člověka, podnět nezaloží', function () {
    $invoice = DocumentDrafts::create($this->company, job: $this->job);
    $person = CompanyContext::run($this->company->id, fn () => (string) Jobs::load($this->company, $this->job)->customer_person_id);
    PersonDocuments::move($this->company, $invoice, $person);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($invoice, lumpSum: 1240000))->ok())->toBeTrue();

    expect(overdueCues($this->company))->toBe([]);
});
