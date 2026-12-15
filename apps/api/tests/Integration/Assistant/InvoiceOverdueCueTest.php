<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\AssistantMode;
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
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Documents\PersonDocuments;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Rules;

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
 * | doklad bez zakázky (jen na člověka) s místností | podnět nad jeho místností (ADR 0002) |
 * | doklad bez zakázky bez místnosti člověka | žádný podnět |
 * | čas ranní porady v dohodě `briefing_time` (6:00) | podnět na 6:00, ne na 7:00 |
 * | zpracování po splatnosti, nulový zbytek, částečná úhrada | podnět v minulosti; bez zbytku žádný; se zbytkem dál platí |
 * | probuzení 20. 11. v 7:00 (`assistant:cues`) | myslící tah nad zakázkou; složka ukáže doklad po splatnosti |
 * | druhá firma | podnět jen ve své firmě |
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

it('doklad bez zakázky, jen na člověka bez místnosti, podnět nezaloží', function () {
    $invoice = DocumentDrafts::create($this->company, job: $this->job);
    $person = CompanyContext::run($this->company->id, fn () => (string) Jobs::load($this->company, $this->job)->customer_person_id);
    PersonDocuments::move($this->company, $invoice, $person);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($invoice, lumpSum: 1240000))->ok())->toBeTrue();

    expect(overdueCues($this->company))->toBe([]);
});

it('doklad bez zakázky, jen na člověka s místností, založí podnět nad jeho místností', function () {
    // Zákazník zakázky s číslem, ze kterého už napsal: jeho místnost vznikne z příchozí SMS.
    $job = DocumentDrafts::job($this->company, '+420777123456');
    $room = ReplyTurns::room($this->company);
    $person = CompanyContext::run($this->company->id, fn () => (string) Jobs::load($this->company, $job)->customer_person_id);
    $invoice = DocumentDrafts::create($this->company, job: $job);
    PersonDocuments::move($this->company, $invoice, $person);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($invoice, lumpSum: 1240000))->ok())->toBeTrue();

    expect(overdueCues($this->company))->toBe([
        ["room:{$room}", CueKind::Timer, InvoiceOverdueCues::sourceRef($invoice), '2026-11-20T06:00:00Z', '2026-11-20'],
    ]);
});

it('čas podnětu je ráno z dohody briefing_time, ne napevno 7:00', function () {
    expect(Rules::agree($this->company, 'briefing_time', 'company', $this->company->id, 'Poradu máme ráno v 6:00 a večer v 17:00.', ['morning' => '06:00', 'evening' => '17:00'])->ok())->toBeTrue();
    overdueCueInvoice($this->company, $this->job);

    expect(array_column(overdueCues($this->company), 3))->toBe(['2026-11-20T05:00:00Z']);
});

it('doklad zpracovaný až po splatnosti dostane podnět v minulosti, který plánovač vezme hned', function () {
    overdueCueInvoice($this->company, $this->job);
    test()->travelTo(Appointments::at('2026-11-25 10:00'));

    expect(array_column(overdueCues($this->company), 3))->toBe(['2026-11-20T06:00:00Z']);
});

it('doklad bez zbytku k úhradě v době zpracování podnět nezaloží, s částečnou úhradou ano', function () {
    $paid = overdueCueInvoice($this->company, $this->job);
    $partial = overdueCueInvoice($this->company, DocumentDrafts::job($this->company));
    $tradesman = Actor::tradesman($this->company->id, $this->owner->id);
    expect(CompanyActions::run($this->company, new RecordManualPayment($paid), actor: $tradesman)->ok())->toBeTrue()
        ->and(CompanyActions::run($this->company, new RecordManualPayment($partial, 500000), actor: $tradesman)->ok())->toBeTrue();

    expect(array_column(overdueCues($this->company), 2))->toBe([InvoiceOverdueCues::sourceRef($partial)]);
});

it('podnět jedné firmy druhá firma nevidí', function () {
    $other = Companies::create('Dvořák okna');
    $otherInvoice = overdueCueInvoice($other, DocumentDrafts::job($other));
    overdueCueInvoice($this->company, $this->job);

    expect(array_column(overdueCues($other), 2))->toBe([InvoiceOverdueCues::sourceRef($otherInvoice)])
        ->and(overdueCues($this->company))->toHaveCount(1);
});

it('plánovač 20. 11. v 7:00 probudí myšlení nad zakázkou a složka ukáže fakturu po splatnosti', function () {
    $invoice = overdueCueInvoice($this->company, $this->job);
    overdueCues($this->company);
    Queue::fake([RunAssistantTurn::class]);

    test()->travelTo(Appointments::at('2026-11-20 06:59'));
    test()->artisan('assistant:cues')->assertSuccessful();
    $wakeRequested = fn () => CompanyContext::run($this->company->id, fn () => AssistantCue::query()->where('source_ref', InvoiceOverdueCues::sourceRef($invoice))->value('wake_requested_at'));
    expect($wakeRequested())->toBeNull();

    test()->travelTo(Appointments::at('2026-11-20 07:00'));
    test()->artisan('assistant:cues')->assertSuccessful();
    expect($wakeRequested())->not->toBeNull();
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $turn) => $turn->mode === AssistantMode::Watcher && $turn->subjectType === 'job' && $turn->subjectId === $this->job);
    $items = Dossiers::of($this->company, 'job', $this->job, Appointments::at('2026-11-20 07:00'))['open_items'][DocumentItems::NAME] ?? [];

    expect(array_column($items, 'document_id'))->toBe([$invoice])
        ->and($items[0]['billing_state'])->toBe('overdue');
});
