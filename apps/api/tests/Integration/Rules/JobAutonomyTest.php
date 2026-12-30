<?php

use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\ProposeRule\ProposeRuleTool;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\ApiContract;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Dohoda o samostatnosti jen na jedné zakázce (#2537, scénář 15 přílohy ADR 0051).
 *
 * | Situace | Co se stane |
 * |---|---|
 * | řemeslník řekne větu o jedné zakázce | karta jmenuje zakázku, po schválení dohoda platí jen na ní a Šuplík ji ukáže se zakázkou |
 * | „jednej sama“ jen na zakázce, zákazník si řekne o termín a zakázku ví jen model | termín se podrží a čeká na řemeslníka, neskončí `above_ceiling` |
 * | „jednej sama“ na jediné otevřené zakázce, volání ji nenese | čeká na řemeslníka |
 * | táž zakázka, dohoda „jednej sama“ i u zákazníka | termín je domluvený |
 * | „zeptej se“ na jiné zakázce téhož zákazníka | termín čeká na řemeslníka: zakázku ví jen model |
 * | „jednej sama“ na zakázce proti zákazu u zákazníka, stejná oblast | karta střet neřekne, zakázka je přesnější |
 * | „ve všem jednej sama“ na zakázce proti zákazu jedné oblasti u zákazníka | karta střet řekne |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    TradesmanTurns::install();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    ['token' => $this->token, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::create('Hájek podlahy');
    Companies::addMember($this->company, $user);
    $this->scene = Appointments::scene($this->company, workerId: $user->id);
    $this->other = Jobs::create($this->company, $this->scene->customerId, 'Kuchyň');
    BlindFake::knows($this->scene->jobId, 'zakázku by Bára našla přes search_records; hledání tu test nehraje');
    Turns::drainEvents();
});

afterEach(fn () => HoldTurns::repair());

it('věta řemeslníka o jedné zakázce: karta ji jmenuje, dohoda platí jen na ní a Šuplík ji ukáže', function (string $level, string $sentence) {
    Rules::id(Rules::agree($this->company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => $level === 'ask' ? 'act' : 'ask', 'area' => 'appointments']));
    $model = TradesmanTurns::ask($this->scene, 'U téhle zakázky '.($level === 'ask' ? 'se na termíny ptej.' : 'termíny vyřizuj sama.'), [
        Reply::withToolCall(ProposeRuleTool::NAME, ['about_price_or_discount' => false, 'kind' => 'autonomy', 'sentence' => 'U téhle zakázky to dělej takhle.', 'scope' => 'job', 'scope_id' => $this->scene->jobId, 'params' => ['level' => $level, 'area' => 'appointments']], id: 'call_rule'),
        Reply::withText('Potvrď to na kartě.'),
    ]);
    Turns::drainEvents();
    expect(ReplyTurns::results($model)[0][1])->toBeFalse(json_encode(ReplyTurns::results($model), JSON_UNESCAPED_UNICODE));
    $card = CompanyContext::run($this->company->id, fn (): Proposal => Proposal::query()->where('type', 'approval')->sole());
    Proposals::answer($this->company, $this->scene->workerId, $card->id, ['decision' => 'approve']);
    Turns::drainEvents();

    $drawer = $this->withToken($this->token)->getJson("/api/companies/{$this->company->id}/drawer/agreements");
    ApiContract::matches($drawer, 'GET', '/companies/{company}/drawer/agreements');
    $shown = array_values(array_filter($drawer->json('rules'), fn (array $rule): bool => $rule['scope']['type'] === 'job'));
    $granted = fn (string $job): bool => Rules::decide($this->company, Rules::initiatedMessage('appointments', 'appointments', false, $this->scene->customerId, jobId: $job))->allowed();

    expect($card->payload['text'])->toContain('Koupelna Nováková')
        ->and(Proposals::load($this->company, $card->id)->outcome)->toBe(SettlementOutcome::Approved)
        ->and($shown)->toHaveCount(1)
        ->and($shown[0]['scope']['id'])->toBe($this->scene->jobId)
        ->and($shown[0]['sentence'])->toBe($sentence)
        ->and([$granted($this->scene->jobId), $granted($this->other)])->toBe([$level === 'act', $level === 'ask']);
})->with([
    '„ptej se“' => ['ask', 'Ve věcech o termínech se nejdřív zeptej.'],
    '„jednej sama“' => ['act', 'Ve věcech o termínech jednej sama.'],
]);

it('podržení termínu, u kterého zakázku ví jen model: povolení jen na ní nestačí a čeká na řemeslníka, neskončí odmítnutím', function (array $agreements, AppointmentState $state) {
    foreach ($agreements as [$scope, $level]) {
        $id = match ($scope) {
            'person' => $this->scene->customerId, 'job' => $this->scene->jobId, 'other' => $this->other,
        };
        Rules::id(Rules::agree($this->company, 'autonomy', $scope === 'person' ? 'person' : 'job', $id, Rules::COMPOSED, ['level' => $level, 'area' => 'appointments']));
    }

    Turns::registerTestModules();
    $result = HoldTurns::turn($this->scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $this->scene->jobId));
    HoldTurns::consumers();

    expect($result->isError)->toBeFalse()
        ->and(array_map(fn ($appointment) => $appointment->state, HoldTurns::appointments($this->scene)))->toBe([$state]);
})->with([
    '„jednej sama“ jen na té zakázce' => [[['job', 'act']], AppointmentState::AwaitingTradesman],
    '„jednej sama“ jen na jiné zakázce' => [[['other', 'act']], AppointmentState::AwaitingTradesman],
    '„jednej sama“ u zákazníka i na zakázce' => [[['person', 'act'], ['job', 'act']], AppointmentState::Agreed],
    '„jednej sama“ u zákazníka, „zeptej se“ na jiné zakázce' => [[['person', 'act'], ['other', 'ask']], AppointmentState::AwaitingTradesman],
]);

// Zakázku tu vybral kód, brána ale rozhodovala dřív, než ji znal: bez povolení u zákazníka zůstává podržení žádostí.
it('podržení bez zakázky u zákazníka s jedinou otevřenou, na které platí „jednej sama“: čeká na řemeslníka, neskončí odmítnutím', function () {
    Appointments::ok(CompanyActions::run($this->company, new OverrideJobStatus($this->other, JobStatus::Lost, 1, CloseReason::CustomerRejected)));
    Rules::id(Rules::agree($this->company, 'autonomy', 'job', $this->scene->jobId, Rules::COMPOSED, ['level' => 'act', 'area' => 'appointments']));

    Turns::registerTestModules();
    $result = HoldTurns::turn($this->scene, HoldTurns::input(Appointments::slot('2026-11-11 09:00'), null));
    HoldTurns::consumers();

    expect($result->isError)->toBeFalse()
        ->and(array_map(fn ($appointment) => $appointment->state, HoldTurns::appointments($this->scene)))->toBe([AppointmentState::AwaitingTradesman]);
});

it('samostatnost na zakázce proti zákazu u zákazníka: ve stejné oblasti rozhodne zakázka beze slova, v širší karta střet řekne', function (array $params, bool $crossing) {
    Rules::id(Rules::agree($this->company, 'never_initiate', 'person', $this->scene->customerId, Rules::COMPOSED, ['forbids' => true, 'topic' => 'messages']));
    $this->travelTo(Appointments::at('2026-11-09 10:05'));
    $card = Proposals::approval($this->company, HoldTurns::room($this->scene), ['type' => AgreeRuleCommand::NAME, 'input' => ['kind' => 'autonomy', 'params' => $params, 'sentence' => 'U téhle zakázky jednej sama.', 'scope_type' => 'job', 'scope_id' => $this->scene->jobId]], text: null);

    $list = $this->withToken($this->token)->getJson("/api/companies/{$this->company->id}/proposals")->assertOk();
    $shown = array_find($list->json('proposals'), fn (array $shown): bool => $shown['id'] === $card);

    expect(isset($shown['asks_because']))->toBe($crossing);
})->with([
    'stejná oblast' => [['level' => 'act', 'area' => 'messages'], false],
    've všem' => [['level' => 'act'], true],
]);
