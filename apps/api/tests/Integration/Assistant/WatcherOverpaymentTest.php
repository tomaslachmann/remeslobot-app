<?php

use App\Domain\Actions\Actor;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\RunAssistantTurn;
use App\Domain\Assistant\Tools\AskForDecision\AskForDecisionTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Billing\DocumentBilling;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Rooms\MessageDirection;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Actions\IssueDocumentContent;
use Tests\Support\Appointments;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Documents\CreditNotes;
use Tests\Support\Documents\DocumentDrafts;
use Tests\Support\Proposals;

/*
 * Přeplatek po dobropisu (#1524, story #1516, UC-7; zakladatel 25. 11. 2026: „Bára to jen řekne (Doporučeno)“: řekne
 * řemeslníkovi, že zákazníkovi dluží, a zeptá se, jestli peníze vrátil; nic se neeviduje). Šev 3: slepý fake model,
 * skutečný myslící tah nad zakázkou z podnětů dobropisu (#1518) a odpovědi na otázku (#1178), skutečná složka (#1517).
 *
 * | Situace | Výsledek |
 * |---|---|
 * | zaplaceno 12 400, dobropis 2 000 | dobropis probudí myšlení nad zakázkou, složka nese dluh zákazníkovi 200 000 haléřů; otázka řemeslníkovi „Novákovi vracíš 2 000 Kč…“ nad zakázkou |
 * | přeplatek ve složce | zákazníkovi nic, ani po odpovědi řemeslníka |
 * | řemeslník odpoví „vrátil“ | další myšlení má ve složce přeplatek i jeho odpověď (ptala se, neptá se znovu); platba ani jiný zápis nevznikne, zbytek dokladu −2 000 beze změny |
 *
 * Kde a jak dlouho je přeplatek ve složce (zakázka, porada, člověk, okno od dobropisu), zkouší `DossierOpenDocumentsTest`.
 * Konzumenti vidí jen commitnuté události, proto čistá databáze.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

const OVERPAYMENT_QUESTION = 'Novákovi vracíš 2 000 Kč, zaplatil celou fakturu a pak dostal dobropis. Už jsi mu je vrátil?';

beforeEach(function () {
    Queue::fake([RunAssistantTurn::class]);
    Proposals::registerTestModules();
    test()->travelTo(Appointments::at('2026-11-05 10:00'));
    $this->company = Companies::create('Hájek podlahy');
    $this->tradesman = Proposals::tradesman($this->company);
    $this->job = DocumentDrafts::job($this->company);
    // Konzument podnětů čte od okamžiku, kdy se poprvé spustí (`StartFrom::Now`).
    app(EventConsumers::class)->run();
    $this->invoice = DocumentDrafts::create($this->company, job: $this->job);
    expect(CompanyActions::run($this->company, new IssueDocumentContent($this->invoice, lumpSum: 1240000))->ok())->toBeTrue();
    expect(CompanyActions::run($this->company, new RecordManualPayment($this->invoice, null), actor: Actor::tradesman($this->company->id, $this->tradesman))->ok())->toBeTrue();
    test()->travelTo(Appointments::at('2026-11-12 09:00'));
    expect(CreditNotes::issue($this->company, $this->invoice, [CreditNotes::amount(1, 200000)], -200000)->ok())->toBeTrue();
    Turns::drainEvents();
    // Začátek tahu dává databáze, jejíž hodiny s testem necestují; složka se skládá k němu.
    Turns::startAt(Appointments::at('2026-11-12 12:00'));
});

/** Myslící tah nad zakázkou z čekajících podnětů; odpovědi modelu v pořadí volání. @param list<Reply> $replies */
function overpaymentThought(Company $company, string $job, array $replies): FakeModel
{
    $model = FakeModel::swap($replies);
    app(AssistantTurns::class)->run($company->id, JobSubject::NAME, $job, AssistantMode::Watcher);
    Turns::drainEvents();

    return $model;
}

/** Stav po myšlení: karty, odchozí zprávy zákazníkům, platby a zbytek faktury. @return array{cards: list<array{string, string, string}>, outbound: int, payments: int, outstanding: int} */
function overpaymentState(Company $company, string $invoice): array
{
    return CompanyContext::run($company->id, fn () => [
        'cards' => Proposal::query()->orderBy('created_at')->get()->map(fn (Proposal $card) => [$card->type, $card->subject_type, $card->subject_id])->all(),
        'outbound' => DB::table('room_messages')->where('direction', MessageDirection::Outbound->value)->count(),
        'payments' => DB::table('payments')->count(),
        'outstanding' => DocumentBilling::outstanding(DocumentDrafts::load($company, $invoice)),
    ]);
}

it('dobropis po úhradě probudí myšlení nad zakázkou se složkou s dluhem v haléřích; otázka jde řemeslníkovi, zákazníkovi nic', function () {
    $model = overpaymentThought($this->company, $this->job, [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => OVERPAYMENT_QUESTION], id: 'call_ask'),
        ReplyTurns::silent(),
    ]);

    expect($model->prompts()[0]->system)->toContain('"overpaid_hellers":200000')->toContain('"outstanding_hellers":-200000')
        ->and(ReplyTurns::results($model)[0])->toBe([AskForDecisionTool::ASKED, false])
        ->and(overpaymentState($this->company, $this->invoice))->toBe([
            'cards' => [['question', JobSubject::NAME, $this->job]],
            'outbound' => 0,
            'payments' => 1,
            'outstanding' => -200000,
        ]);
});

it('„vrátil“: další myšlení vidí přeplatek i odpověď, nic se nezapíše, zákazníkovi nic a druhá otázka nevznikne', function () {
    overpaymentThought($this->company, $this->job, [
        Reply::withToolCall(AskForDecisionTool::NAME, ['topic_kind' => 'other', 'question' => OVERPAYMENT_QUESTION], id: 'call_ask'),
        ReplyTurns::silent(),
    ]);
    $card = CompanyContext::run($this->company->id, fn () => (string) Proposal::query()->sole()->id);
    test()->travelTo(Appointments::at('2026-11-12 11:00'));
    expect(Proposals::answer($this->company, $this->tradesman, $card, ['text' => 'Jo, vrátil jsem mu je hotově.'])->ok())->toBeTrue();
    Turns::drainEvents();

    $model = overpaymentThought($this->company, $this->job, [ReplyTurns::silent()]);
    $system = $model->prompts()[0]->system;

    expect($system)->toContain('"overpaid_hellers":200000')->toContain('Jo, vrátil jsem mu je hotově.')->toContain(OVERPAYMENT_QUESTION)
        ->and(overpaymentState($this->company, $this->invoice))->toBe([
            'cards' => [['question', JobSubject::NAME, $this->job]],
            'outbound' => 0,
            'payments' => 1,
            'outstanding' => -200000,
        ]);
});
