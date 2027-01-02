<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Appointments\Actions\ProposeAppointmentTime;
use App\Domain\Appointments\Proposer;
use App\Domain\Assistant\Tools\ConfirmOfferedTime\ConfirmOfferedTimeTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\TurnNotice;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Domain\Rules\Actions\EndRule;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Rules\Kinds\Autonomy\AutonomyKind;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\RecordingDecision;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Risk\GateCeiling;
use Tests\Support\Rules;

/*
 * „Ano“ zákazníka a dohoda o termínech (#1615; výklad orchestrátora podle zakladatele 5. 12. 2026: „bara ma podrzet termin
 * a potvrdit sama“, „kazda akce je i autoriazce dohoda. tzn muze to uziovatel zakazat“; potvrdí zakladatel v PR #1969).
 * Potvrzení nabídnutého času patří do oblasti termínů. Produkční vazba povolení (`AutonomyRules`) s výchozími dohodami nové
 * firmy, přes šev tahu zákazníka s fake modelem a skutečnou bránu. „Teď“ je pondělí 9. 11. 2026 10:00, nabídnutý čas
 * čtvrtek 12. 11. 9:00.
 *
 * | dohoda o termínech | čas schválil řemeslník | čas vybrala Bára |
 * |---|---|---|
 * | výchozí, platí | domluvený, proveď a oznam (#1083 beze změny) | domluvený, původ „vybrala Bára“ |
 * | ukončená, nebo změněná na „zeptej se“ | domluvený, provede se rovnou (#1083 platí dál) | nepotvrdí, `NOT_OFFERED`, bez karty |
 * | dohoda jen na zakázce | – | rozhoduje zakázka termínu: zná ji záznam, model poslal jen čas (#2537) |
 */
uses(CleanDatabase::class);

const AGREEMENT_OFFERED_AT = '2026-11-12T09:00:00+01:00';

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->room = HoldTurns::room($this->scene);
    $this->agreements = [];
    foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
        $this->agreements[Rules::id(CompanyActions::run($this->scene->company, $agreement, actor: $this->scene->tradesman()))] = $agreement;
    }
});

afterEach(fn () => Turns::repairInserts());

/** Čas, který řemeslník sám schválil: podržení zákazníka přesunuté řemeslníkem na čtvrtek 9:00, čeká na zákazníka. */
function agreementTradesmanTime(Appointments $scene): string
{
    $id = $scene->held($scene->customer(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->propose($scene->tradesman(), $id, Appointments::slot('2026-11-12 09:00')));

    return $id;
}

/** Čas, který vybrala Bára: její podržení posunula s platnou dohodou na čtvrtek 9:00, čeká na zákazníka. */
function agreementAssistantTime(Appointments $scene): string
{
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->propose(GateCeiling::under($scene->assistant(), ProposeAppointmentTime::class, $scene->customerId), $id, Appointments::slot('2026-11-12 09:00')));

    return $id;
}

/**
 * Odvolá dohodu o termínech: `ended` ukončí výchozí dohody, `ask` změní úroveň na „zeptej se“. Dohoda platí aspoň chvíli,
 * ukončení ani nahrazení ve stejném okamžiku verze dohody nedovolí.
 */
function agreementRevoked(mixed $test, string $how): void
{
    $test->travel(1)->minutes();
    foreach ($test->agreements as $id => $agreement) {
        // Úroveň mají jen dohody o samostatnosti, dohoda o odpovědích zákazníkům (#1446) ne.
        // Nahrazení dohody o širší oblasti ukončí i dohodu o užší s jinou úrovní (`message_receipts` uvnitř zpráv, #56).
        if ($how !== 'ended' && ($agreement->kind !== AutonomyKind::NAME || Rules::version($test->scene->company, $id)->valid_until !== null)) {
            continue;
        }
        Appointments::ok($how === 'ended'
            ? CompanyActions::run($test->scene->company, new EndRule($id), actor: $test->scene->tradesman())
            : Rules::agree($test->scene->company, $agreement->kind, 'company', null, Rules::COMPOSED, [...$agreement->params, 'level' => AutonomyKind::ASK], supersedes: $id));
    }
}

/** Tah zákazníka, ve kterém Bára na „ano“ zavolá `confirm_offered_time` na čtvrtek 9:00 a skončí textem. */
function agreementAcceptedTurn(mixed $test): ToolOutcome
{
    HoldTurns::consumers();
    Turns::drainEvents();
    FakeModel::swap([Reply::withToolCall(ConfirmOfferedTimeTool::NAME, ['starts_at' => AGREEMENT_OFFERED_AT], id: 'call_accept'), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);
    Turns::run($test->scene->company, $test->room);
    HoldTurns::consumers();

    return RecordingDecision::output('call_accept');
}

/** @return int zprávy řemeslníkovi z tahu (subjekt místnost) */
function agreementNotices(mixed $test): int
{
    return CompanyContext::run($test->scene->company->id, fn () => Proposal::query()->where('type', 'notice')->where('subject_type', 'room')->count());
}

it('„o termínech mi nedávej vědět“: termín je domluvený a Bára se nedozví, že řemeslník dostal zprávu', function () {
    agreementTradesmanTime($this->scene);
    Rules::id(Rules::agree($this->scene->company, 'notify', 'company', null, Rules::COMPOSED, ['mode' => 'log', 'about' => 'appointments']));

    $text = agreementAcceptedTurn($this)->text;

    expect($text)->toStartWith('Termín je domluvený. Napiš')->toContain(TurnNotice::UNTOLD)->not->toContain('a řemeslník dostal zprávu');
});

it('s výchozí dohodou o termínech Bára na „ano“ potvrdí čas řemeslníka i čas, který vybrala sama: proveď a oznam, řemeslník jednu zprávu', function (Closure $time, Proposer $origin) {
    $id = $time($this->scene);

    $result = agreementAcceptedTurn($this);

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:execute_and_notify')
        ->not->toContain('gate_decision:propose')
        ->and($result->isError)->toBeFalse()
        ->and($result->text)->toStartWith(TurnNotice::saying(ConfirmOfferedTimeTool::AGREED, true))
        ->and([$this->scene->load($id)->state, $this->scene->load($id)->proposed_by])->toBe([AppointmentState::Agreed, $origin])
        ->and(agreementNotices($this))->toBe(1)
        ->and($this->scene->proposals('approval'))->toBe([]);
})->with([
    'čas řemeslníka' => [fn (Appointments $s) => agreementTradesmanTime($s), Proposer::Tradesman],
    'čas Báry' => [fn (Appointments $s) => agreementAssistantTime($s), Proposer::Assistant],
]);

it('po odvolání dohody o termínech Bára čas řemeslníka na „ano“ potvrdí dál, bez karty (#1083)', function (string $how) {
    $id = agreementTradesmanTime($this->scene);
    agreementRevoked($this, $how);

    $result = agreementAcceptedTurn($this);

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:execute')
        ->not->toContain('gate_decision:execute_and_notify')
        ->not->toContain('gate_decision:propose')
        ->and($result->isError)->toBeFalse()
        ->and($this->scene->load($id)->state)->toBe(AppointmentState::Agreed)
        ->and(agreementNotices($this))->toBe(1)
        ->and($this->scene->proposals('approval'))->toBe([]);
})->with(['ukončená dohoda' => 'ended', 'dohoda „zeptej se“' => 'ask']);

it('po odvolání dohody o termínech čas, který vybrala Bára, na „ano“ nepotvrdí: zůstane čekat na zákazníka, bez karty a bez zprávy', function (string $how) {
    $id = agreementAssistantTime($this->scene);
    agreementRevoked($this, $how);

    $result = agreementAcceptedTurn($this);

    expect(Turns::steps($this->scene->company))->toContain('gate_decision:execute')
        ->not->toContain('gate_decision:propose')
        ->and($result->isError)->toBeTrue()
        ->and($result->text)->toBe(ConfirmOfferedTimeTool::NOT_OFFERED)
        ->and([$this->scene->load($id)->state, $this->scene->load($id)->proposed_by])->toBe([AppointmentState::AwaitingCustomer, Proposer::Assistant])
        ->and(agreementNotices($this))->toBe(0)
        ->and($this->scene->proposals('approval'))->toBe([]);
})->with(['ukončená dohoda' => 'ended', 'dohoda „zeptej se“' => 'ask']);

it('zakázku termínu zná záznam: rozhoduje dohoda na ní, dohoda na jiné zakázce zákazníka ne', function (?string $company, array $jobs, bool $agreed) {
    $id = agreementAssistantTime($this->scene);
    if ($company !== null) {
        agreementRevoked($this, $company);
    }
    $other = Jobs::create($this->scene->company, $this->scene->customerId, 'Kuchyň');
    foreach ($jobs as $which => $level) {
        Appointments::ok(Rules::agree($this->scene->company, AutonomyKind::NAME, 'job', $which === 'recorded' ? $this->scene->jobId : $other, Rules::COMPOSED, ['level' => $level, 'area' => 'appointments']));
    }

    $result = agreementAcceptedTurn($this);

    expect($result->isError)->toBe(! $agreed)
        ->and($this->scene->load($id)->state)->toBe($agreed ? AppointmentState::Agreed : AppointmentState::AwaitingCustomer);
})->with([
    'firma „zeptej se“, zakázka termínu „jednej sama“' => ['ask', ['recorded' => 'act'], true],
    'jen zakázka termínu „jednej sama“' => ['ended', ['recorded' => 'act'], true],
    'firma „jednej sama“, jiná „zeptej se“' => [null, ['other' => 'ask'], true],
    'firma „jednej sama“, zakázka termínu „zeptej se“' => [null, ['recorded' => 'ask'], false],
    'jen jiná „jednej sama“' => ['ended', ['other' => 'act'], false],
]);
