<?php

use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\TestGateStep;
use Tests\Support\Assistant\TradesmanTestMode;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Proposals;
use Tests\Support\Risk\CommitToCustomer;
use Tests\Support\Risk\GrantedAreas;
use Tests\Support\Risk\RiskActions;
use Tests\Support\Risk\RiskTool;
use Tests\Support\Rooms;

/*
 * Brána jako tabulka třída × režim × samostatnost × scénář (#345, návrh §1.4, §2.3): sloupce jsou
 * kroky brány v registru, platí nejpřísnější rozhodnutí a po odmítnutí se další krok neptá.
 * Povolení oblasti platí pro strop verdiktu (#344), jen když na něm rozhodnutí stojí.
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    RiskTool::register(['commit' => CommitToCustomer::class]);
    GrantedAreas::install(false);
});

/** Tah v rozhovoru za uživatele, ve kterém model zavolá jeden nástroj. */
function tableTurn(Company $company, string $tool): FakeModel
{
    TradesmanTestMode::$actsFor = Proposals::tradesman($company);
    $room = (string) Rooms::hiddenCall($company, 'call-1', 'Vzkaz: zařiď to.')->roomId;
    $model = FakeModel::swap([Reply::withToolCall($tool, [], id: "call_{$tool}"), Reply::withText('Hotovo.')]);
    Turns::run($company, $room, AssistantMode::Tradesman);

    return $model;
}

/** @return list<array{gate_decision: string, ceiling: string|null, ceiling_granted: bool}> */
function tableVerdicts(Company $company): array
{
    return CompanyContext::run($company->id, fn () => DB::table('assistant_turn_steps')->where('kind', 'gate_decision')->orderBy('seq')
        ->get(['gate_decision', 'ceiling', 'ceiling_granted'])->map(fn (object $step) => (array) $step)->all());
}

it('přísnější sloupec přebije povolení oblasti: návrh místo proveď a oznam, strop bez povolení', function () {
    GrantedAreas::install(true);
    TestGateStep::register(StepVerdict::of(RiskDecision::propose('test')));
    $a = Companies::create('Hájek instalatérství');

    tableTurn($a, 'commit');

    expect(tableVerdicts($a))->toBe([['gate_decision' => 'propose', 'ceiling' => 'execute', 'ceiling_granted' => false]])
        ->and(RiskActions::$executed)->toBe([]);
});

it('volnější sloupec rozhodnutí třídy rizika nezmění: proveď a oznam s povolením ve stropu', function () {
    GrantedAreas::install(true);
    TestGateStep::register(StepVerdict::pass());
    $a = Companies::create('Hájek instalatérství');

    tableTurn($a, 'commit');

    expect(tableVerdicts($a))->toBe([['gate_decision' => 'execute_and_notify', 'ceiling' => 'execute_and_notify', 'ceiling_granted' => true]])
        ->and(RiskActions::$executed)->toBe([CommitToCustomer::class]);
});

it('proveď a oznam nezahodí, že volání tah ukončilo: model se znovu nevolá', function () {
    GrantedAreas::install(true);
    TestGateStep::register(StepVerdict::pass());
    RiskTool::$endsTurn = true;
    $a = Companies::create('Hájek instalatérství');

    $model = tableTurn($a, 'commit');

    expect(tableVerdicts($a)[0]['gate_decision'])->toBe('execute_and_notify')
        ->and(RecordingDecision::output('call_commit')->endsTurn)->toBeTrue()
        ->and($model->remaining())->toBe(1);
});

it('sloupec se stejnou přísností bez povolení povolení třídy rizika nepřidá: strop proveď a oznam bez povolení', function () {
    // Samostatnost „proveď a oznam“ bez povolení ho nastavit nesmí (#345 z 3. 11., review #375 L1).
    GrantedAreas::install(true);
    TestGateStep::register(StepVerdict::of(new RiskDecision(Verdict::ExecuteAndNotify, 'test')));
    $a = Companies::create('Hájek instalatérství');

    tableTurn($a, 'commit');

    expect(tableVerdicts($a))->toBe([['gate_decision' => 'execute_and_notify', 'ceiling' => 'execute_and_notify', 'ceiling_granted' => false]]);
});

it('po odmítnutí se další sloupec neptá: nástroj mimo režim nic nenačte', function () {
    TestGateStep::register(StepVerdict::pass());
    $a = Companies::create('Hájek instalatérství');

    tableTurn($a, 'neexistuje');

    expect(tableVerdicts($a))->toBe([['gate_decision' => 'reject', 'ceiling' => Verdict::Execute->value, 'ceiling_granted' => false]])
        ->and(TestGateStep::$asked)->toBe([])
        ->and(GrantedAreas::$asked)->toBe([]);
});

it('nástroj, který režim tahu nemá, brána odmítne dřív, než se zeptá na povolení', function () {
    GrantedAreas::install(true);
    TestGateStep::register(StepVerdict::pass());
    RiskTool::$modes = [AssistantMode::Customer];
    $a = Companies::create('Hájek instalatérství');

    $model = tableTurn($a, 'commit');

    expect(array_column(tableVerdicts($a), 'gate_decision'))->toBe(['reject'])
        ->and(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain('Nástroj commit tu nemáš.')
        ->and(TestGateStep::$asked)->toBe([])
        ->and(GrantedAreas::$asked)->toBe([])
        ->and(RiskActions::$executed)->toBe([]);
});

it('odmítnutí sloupce dostane model jako důvod', function () {
    TestGateStep::register(StepVerdict::reject('Tohle je mimo scénář, předej to řemeslníkovi.'));
    $a = Companies::create('Hájek instalatérství');

    $model = tableTurn($a, 'commit');

    expect(array_column(tableVerdicts($a), 'gate_decision'))->toBe(['reject'])
        ->and(json_encode($model->prompts()[1]->messages, JSON_UNESCAPED_UNICODE))->toContain('Tohle je mimo scénář, předej to řemeslníkovi.')
        ->and(RiskActions::$executed)->toBe([]);
});
