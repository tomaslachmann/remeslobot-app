<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Context\Dossier\OpenItems\Documents\DocumentItems;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\TakeCues;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueDropReason;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Assistant\Modes\Watcher\Cues\InvoiceOverdue\InvoiceOverdueCues;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\ListRecords\ListRecordsTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Events\CueSubject;
use App\Domain\Events\EventConsumers;
use App\Domain\Events\EventLog;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\Dossiers;
use Tests\Support\Assistant\RecordTools;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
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
 * | hlídání vypnuté dohodou, i až po vystavení, nebo bez dohody (#2540) | podnět zahozený, tah nevznikne; jiná firma beze změny |
 * | vypnuté mezi probuzením a začátkem tahu | tah podnět nevezme |
 * | znovu zapnuté | další faktura budí, i vystavená při vypnutém; zahozená se nevrací |
 * | vypnuté a u zakázky přišel jiný podnět | myslí se dál |
 * | slité do porady a pak vypnuté | porada ho nedostane; ostatní slité podněty ano |
 * | složka firmy (porada) při vypnutém | bez dokladů po splatnosti; k úhradě zůstávají, složka zakázky beze změny |
 * | vypnuté a řemeslník se ptá na dluhy | výpis faktur ji má |
 * | denní strop vyčerpaný | vypnuté se zahodí, zapnuté se slije do porady |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Proposals::registerTestModules();
    Queue::fake([RunAssistantTurn::class]);
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->owner = Companies::user();
    Companies::addMember($this->company, $this->owner);
    Rules::activity($this->company, true, 'overdue_invoices');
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

/** Zpracuje události; podněty ze samotného vystavení bere jako promyšlené, ať zbyde jen ten po splatnosti. */
function overdueRecorded(Company ...$companies): void
{
    app(EventConsumers::class)->run();
    foreach ($companies as $company) {
        DB::connection(Connections::OWNER)->table('assistant_cues')->where('company_id', $company->id)->where('kind', 'event')->update(['status' => 'thought']);
    }
}

/** Plánovač podnětů v okamžiku `$at` (Praha), bez běhu tahů. */
function overdueWake(string $at): void
{
    Queue::fake([RunAssistantTurn::class]);
    test()->travelTo(Appointments::at($at));
    test()->artisan('assistant:cues')->assertSuccessful();
}

/** @return array{CueStatus, ?CueDropReason, bool} stav podnětu faktury, důvod zahození, jestli probudil */
function overdueCueState(Company $company, string $invoice): array
{
    $cue = CompanyContext::run($company->id, fn () => AssistantCue::query()->where('source_ref', InvoiceOverdueCues::sourceRef($invoice))->firstOrFail());

    return [$cue->status, $cue->drop_reason, $cue->wake_requested_at !== null];
}

const OVERDUE_DROPPED = [CueStatus::Dropped, CueDropReason::ActivityOff, false];

const OVERDUE_WOKEN = [CueStatus::Pending, null, true];

it('„Faktury po splatnosti mi nehlídej“ po vystavení: podnět se zahodí a nikdo nemyslí, jiné firmě budí dál', function () {
    $other = Companies::create('Dvořák okna');
    Rules::activity($other, true, 'overdue_invoices');
    $invoice = overdueCueInvoice($this->company, $this->job);
    $otherInvoice = overdueCueInvoice($other, DocumentDrafts::job($other));
    overdueRecorded($this->company, $other);
    test()->travelTo(Appointments::at('2026-11-10 10:00'));
    Rules::activity($this->company, false, 'overdue_invoices');

    overdueWake('2026-11-20 07:00');

    expect(overdueCueState($this->company, $invoice))->toBe(OVERDUE_DROPPED)
        ->and(overdueCueState($other, $otherInvoice))->toBe(OVERDUE_WOKEN);
    Queue::assertPushed(RunAssistantTurn::class, 1);
    Queue::assertPushed(RunAssistantTurn::class, fn (RunAssistantTurn $turn) => $turn->companyId === $other->id);
});

it('bez dohody o hlídání faktura nikoho nebudí', function () {
    $other = Companies::create('Dvořák okna');
    $invoice = overdueCueInvoice($other, DocumentDrafts::job($other));
    overdueRecorded($other);

    overdueWake('2026-11-20 07:00');

    expect(overdueCueState($other, $invoice))->toBe(OVERDUE_DROPPED);
});

it('vypnuté mezi probuzením a začátkem tahu: tah podnět nevezme', function () {
    $invoice = overdueCueInvoice($this->company, $this->job);
    overdueRecorded($this->company);
    overdueWake('2026-11-20 07:00');
    expect(overdueCueState($this->company, $invoice))->toBe(OVERDUE_WOKEN);
    test()->travel(1)->minutes();
    Rules::activity($this->company, false, 'overdue_invoices');

    $taken = CompanyActions::run($this->company, new TakeCues('job', $this->job, (string) Str::uuid7()));

    expect($taken->data['cue_ids'])->toBe([])
        ->and(array_slice(overdueCueState($this->company, $invoice), 0, 2))->toBe([CueStatus::Dropped, CueDropReason::ActivityOff]);
});

it('po zapnutí budí i faktura vystavená při vypnutém hlídání; ta, která přešla do splatnosti mezitím, se nevrací', function () {
    test()->travel(1)->minutes();
    Rules::activity($this->company, false, 'overdue_invoices');
    $missed = overdueCueInvoice($this->company, $this->job);
    overdueRecorded($this->company);
    test()->travelTo(Appointments::at('2026-11-12 10:00'));
    $later = overdueCueInvoice($this->company, DocumentDrafts::job($this->company));
    overdueRecorded($this->company);
    overdueWake('2026-11-20 07:00');
    Rules::activity($this->company, true, 'overdue_invoices');

    overdueWake('2026-11-27 07:00');

    expect(overdueCueState($this->company, $missed))->toBe(OVERDUE_DROPPED)
        ->and(overdueCueState($this->company, $later))->toBe(OVERDUE_WOKEN);
});

it('vypnuté hlídání nezastaví jiný podnět téže zakázky', function (string $sourceRef) {
    test()->travel(1)->minutes();
    Rules::activity($this->company, false, 'overdue_invoices');
    $due = Appointments::at('2026-11-20 07:00');
    $cue = CompanyActions::run($this->company, new RecordCue('job', $this->job, CueKind::Timer, $sourceRef, $due->toIso8601ZuluString('microsecond'), '2026-11-20'));

    overdueWake('2026-11-20 07:00');

    expect(CompanyContext::run($this->company->id, fn () => AssistantCue::query()->findOrFail($cue->data['cue_id'])->wake_requested_at))->not->toBeNull();
})->with(['jiný podnět dokladu' => 'document:0190a0a0-0000-7000-8000-000000000001:other', 'jiný zdroj se stejným koncem' => 'jiné:0190a0a0-0000-7000-8000-000000000001:overdue']);

it('vypnuté hlídání se ani nad denním stropem neslije do porady, zapnuté ano', function (bool $enabled, CueStatus $status) {
    $invoice = overdueCueInvoice($this->company, $this->job);
    overdueRecorded($this->company);
    test()->travel(1)->minutes();
    Rules::activity($this->company, $enabled, 'overdue_invoices');
    config(['assistant.cues.company_daily_turns' => 0]);

    overdueWake('2026-11-20 07:00');

    expect(overdueCueState($this->company, $invoice)[0])->toBe($status);
})->with(['vypnuté' => [false, CueStatus::Dropped], 'zapnuté' => [true, CueStatus::Merged]]);

/** Vstupy porady, která proběhne v okamžiku `$at`, jak je dostane model: [druh, zdroj]. */
function overdueBriefingInputs(Company $company, string $at): array
{
    Queue::fake([RunAssistantTurn::class]);
    test()->travelTo(Appointments::at($at));
    $model = FakeModel::swap([ReplyTurns::silent()]);
    app(AssistantTurns::class)->run($company->id, CueSubject::COMPANY, $company->id, AssistantMode::Watcher);

    return array_column(json_decode(Turns::inputsOf($model->prompts()[0]), true), 'source_ref');
}

it('podnět slitý ráno do večerní porady: vypnutí přes den platí i pro ni, ostatní slité podněty dostane', function (bool $enabled) {
    $invoice = overdueCueInvoice($this->company, $this->job);
    $other = 'jiné:'.Str::uuid7().':overdue';
    overdueRecorded($this->company);
    $due = Appointments::at('2026-11-20 07:00');
    CompanyActions::run($this->company, new RecordCue('job', $this->job, CueKind::Timer, $other, $due->toIso8601ZuluString('microsecond'), '2026-11-20'));
    config(['assistant.cues.company_daily_turns' => 0]);
    overdueWake('2026-11-20 07:00');
    expect(overdueCueState($this->company, $invoice)[0])->toBe(CueStatus::Merged);
    test()->travelTo(Appointments::at('2026-11-20 10:00'));
    Rules::activity($this->company, $enabled, 'overdue_invoices');

    $sources = overdueBriefingInputs($this->company, '2026-11-20 18:00');

    expect($sources)->toContain($other)
        ->and(in_array(InvoiceOverdueCues::sourceRef($invoice), $sources, true))->toBe($enabled);
})->with(['vypnuté' => false, 'zapnuté' => true]);

it('porada při vypnutém hlídání nemá doklady po splatnosti, ty k úhradě ano; zakázka je má dál', function () {
    $overdue = overdueCueInvoice($this->company, $this->job);
    test()->travelTo(Appointments::at('2026-11-15 10:00'));
    $open = overdueCueInvoice($this->company, DocumentDrafts::job($this->company));
    $shown = fn (string $type, string $id): array => array_column(Dossiers::of($this->company, $type, $id, Appointments::at('2026-11-23 07:00'))['open_items'][DocumentItems::NAME] ?? [], 'document_id');
    expect($shown('company', $this->company->id))->toBe([$overdue, $open]);

    Rules::activity($this->company, false, 'overdue_invoices');

    expect($shown('company', $this->company->id))->toBe([$open])
        ->and($shown('job', $this->job))->toBe([$overdue]);
});

it('na dotaz řemeslníka na dluhy Bára i při vypnutém hlídání fakturu po splatnosti dostane', function () {
    $invoice = overdueCueInvoice($this->company, $this->job);
    test()->travelTo(Appointments::at('2026-11-23 10:00'));
    Rules::activity($this->company, false, 'overdue_invoices');
    $person = CompanyContext::run($this->company->id, fn () => (string) Jobs::load($this->company, $this->job)->customer_person_id);

    $scene = new Appointments($this->company, $this->owner->id, $person, $this->job);
    $run = RecordTools::run($scene, AssistantMode::Tradesman, Actor::assistantFor($this->company->id, $this->owner->id));

    $listed = RecordTools::call($run, ListRecordsTool::NAME, ['kind' => 'invoices', 'billing_state' => 'overdue']);

    expect($listed->isError)->toBeFalse()->and($listed->text)->toContain("invoices/{$invoice}");
});
