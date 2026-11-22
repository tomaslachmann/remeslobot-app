<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\FollowUp\RunFollowUpTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\AcceptedTime\AcceptedTimeClaim;
use App\Domain\Assistant\Tools\SuggestOtherTime\SuggestOtherTimeTool;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\Timezone;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\FollowUpTurns;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Rooms;

/*
 * Tvrzení `accepted_time` u nabídky času potvrzeného na kartě (oprava #1073, varianta A; zakladatel: „Řemeslník ho potvrdí nebo opraví na kartě a pak ho Bára
 * zákazníkovi nabídne.“, 9. 11. 2026: „Odpověď odejde rovnou (Recommended)“). Odejde rovnou jen v navazujícím tahu
 * ke kartě s jiným časem a jen s časem, který na ní řemeslník potvrdil (to hlídá `OtherTimeFollowUpTest`, 2):
 *
 * | Situace | Výsledek |
 * |---|---|
 * | termín má mezitím jiný čas než karta | tvrzení oporu nemá: rada, nic s ním neodejde, schválení nevznikne |
 * | běžný tah zákazníka (ne navazující) | totéž |
 * | navazující tah k jiné kartě (žádost o termín, „Jiný čas“) | totéž |
 *
 * „Teď“ je pondělí 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    TradesmanTurns::install();
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
    $this->room = HoldTurns::room($this->scene);
});

/**
 * Zákazník si podrží středu 9:00 a řemeslník ťukne „Jiný čas“; vrátí ID termínu a job navazujícího tahu.
 *
 * @return array{string, RunFollowUpTurn}
 */
function otherTimeRequested(mixed $test): array
{
    FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $test->scene->jobId)), ReplyTurns::call('Středu 9:00 jsem podržela, ještě ji ověřím.'), ReplyTurns::checkPasses()]);
    Turns::run($test->scene->company, $test->room);
    Turns::drainEvents();
    [$appointment] = HoldTurns::appointments($test->scene);
    CardAnswers::answer($test->scene, offerCards($test, 'appointment_request')[0]->id, ['option' => 'propose']);

    return [$appointment->id, Queue::pushed(RunFollowUpTurn::class)->sole()];
}

/** Bára navrhne čtvrtek 12. 11. 9:00 a řemeslník ho na kartě potvrdí; vrátí job navazujícího tahu po potvrzení. */
function offerConfirmed(mixed $test, RunFollowUpTurn $job): RunFollowUpTurn
{
    $time = IsoTimeRange::toFieldsIn(Appointments::slot('2026-11-12 09:00'), Timezone::fromName(Appointments::TIMEZONE));
    FollowUpTurns::run($job, [Reply::withToolCall(SuggestOtherTimeTool::NAME, ['parts' => [$time]], id: 'call_time'), ReplyTurns::call('Jiný čas vám ověřuji.'), ReplyTurns::checkPasses()]);
    Turns::drainEvents();
    CardAnswers::answer($test->scene, offerCards($test, 'appointment_time')[0]->id, ['option' => 'confirm']);

    return Queue::pushed(RunFollowUpTurn::class)[1];
}

/** @return list<Proposal> otázky firmy s obsahem `$kind` od nejstarší */
function offerCards(mixed $test, string $kind): array
{
    return CompanyContext::run($test->scene->company->id, fn () => array_values(Proposal::query()->where('type', 'question')->where('payload->kind', $kind)->orderBy('created_at')->get()->all()));
}

it('accepted_time u nabídky mimo potvrzený čas z karty nemá oporu: rada, nic s ním neodejde a schválení nevznikne', function (Closure $turn) {
    [$appointment, $job] = otherTimeRequested($this);
    $replies = [
        ReplyTurns::call('Pan Hájek vám může nabídnout zaměření {claim:1}.', [['kind' => AcceptedTimeClaim::NAME, 'appointment_id' => $appointment]]),
        ReplyTurns::call('Čas vám ověřuji.', [], 'call_second'),
        ReplyTurns::checkPasses(),
    ];

    $model = $turn($this, $job, $replies);
    [$text, $isError] = array_slice(ReplyTurns::results($model), -1)[0];

    expect($text)->toContain(AcceptedTimeClaim::NOT_AGREED)
        ->and($isError)->toBeTrue()
        ->and(array_slice($sent = array_column(Turns::outbound($this->scene->company, $this->room), 'body'), -1))->toBe(['Čas vám ověřuji.'])
        ->and(array_filter($sent, fn (string $body) => str_contains($body, 'nabídnout')))->toBe([])
        ->and(CompanyContext::run($this->scene->company->id, fn () => Proposal::query()->where('type', 'approval')->count()))->toBe(0);
})->with([
    'termín má mezitím jiný čas než karta' => [function (mixed $test, RunFollowUpTurn $job, array $replies): FakeModel {
        $next = offerConfirmed($test, $job);
        [$appointment] = HoldTurns::appointments($test->scene);
        Appointments::ok($test->scene->propose($test->scene->tradesman(), $appointment->id, Appointments::slot('2026-11-13 09:00')));
        Turns::drainEvents();

        return FollowUpTurns::run($next, $replies);
    }],
    'běžný tah zákazníka' => [function (mixed $test, RunFollowUpTurn $job, array $replies): FakeModel {
        offerConfirmed($test, $job);
        Rooms::sms($test->scene->company, '777123456', 'Tak jak to tedy bude?');
        $model = FakeModel::swap($replies);
        Turns::run($test->scene->company, $test->room);

        return $model;
    }],
    'navazující tah k žádosti o termín' => [function (mixed $test, RunFollowUpTurn $job, array $replies): FakeModel {
        return FollowUpTurns::run($job, $replies);
    }],
]);
