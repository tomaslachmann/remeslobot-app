<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\FollowUp\LeftWaiting\PrincipalWillReplyTemplate;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\TurnKey;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundMessages;
use App\Domain\Rooms\Outbound\OutboundQueue;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Appointments;
use Tests\Support\Assistant\CardAnswers;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\Outbound;
use Tests\Support\Proposals;

/*
 * „Odmítnout“ u podrženého termínu (#1073; zakladatel 14. 11. 2026: „Šablona „ozve se vám sám“ (Recommended)“,
 * „stejná šablona bez modelu jako po zamítnutí karty, v noci počká na ráno“). Přes šev: tah zákazníka
 * s `create_appointment` a fake modelem, odpověď řemeslníka na kartě, konzumenti událostí. „Teď“ je pondělí
 * 9. 11. 2026 10:00.
 */

uses(CleanDatabase::class);

afterEach(fn () => Turns::repairInserts());

beforeEach(function () {
    app()->bind(OutboundMessages::class, OutboundQueue::class);
    Queue::fake();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    app(EventConsumers::class)->run();
    $this->company = $this->scene->company;
    $this->room = HoldTurns::room($this->scene);
});

/** Zákazník si v tahu podrží středu 9:00; vrátí ID termínu a karty k podržení. */
function heldForDecline(mixed $test): array
{
    FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $test->scene->jobId)), ReplyTurns::call('Středu 9:00 jsem podržela, ještě ji ověřím.'), ReplyTurns::checkPasses()]);
    Turns::run($test->company, $test->room);
    Turns::drainEvents();
    [$appointment] = HoldTurns::appointments($test->scene);
    $card = CompanyContext::run($test->company->id, fn () => (string) Proposal::query()->where('type', 'question')->where('payload->kind', 'appointment_request')->value('id'));

    return [$appointment->id, $card];
}

/** @return list<string> texty šablony „ozve se vám sám“ v místnosti zákazníka */
function declinedHoldTemplates(mixed $test): array
{
    return CompanyContext::run($test->company->id, fn () => DB::table('room_messages')->where('room_id', $test->room)
        ->where('template', PrincipalWillReplyTemplate::NAME)->pluck('body')->all());
}

it('„Odmítnout“: termín se uvolní a zákazník dostane tutéž šablonu jako po zamítnuté kartě', function () {
    [$appointment, $card] = heldForDecline($this);

    CardAnswers::answer($this->scene, $card, ['option' => 'decline']);

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(CompanyContext::run($this->company->id, fn () => Appointment::query()->findOrFail($appointment)->state))->toBe(AppointmentState::Released)
        ->and(declinedHoldTemplates($this))->toBe(['Řemeslník se vám ozve sám.'])
        ->and(CompanyContext::run($this->company->id, fn () => DB::table('room_messages')->where('template', PrincipalWillReplyTemplate::NAME)->value('initiated_by')))->toBe('assistant');
});

it('šablonu nepošle potvrzení, „Jiný čas“, vlastní slova ani neprovedené odmítnutí', function (array $answer, ?Closure $meanwhile, SettlementOutcome $outcome) {
    [$appointment, $card] = heldForDecline($this);
    if ($meanwhile !== null) {
        $meanwhile($this, $appointment);
    }

    CardAnswers::answer($this->scene, $card, $answer);

    expect(Proposals::load($this->company, $card)->outcome)->toBe($outcome)
        ->and(declinedHoldTemplates($this))->toBe([]);
})->with([
    'potvrdit' => [['option' => 'confirm'], null, SettlementOutcome::Answered],
    'jiný čas' => [['option' => 'propose'], null, SettlementOutcome::Answered],
    'vlastní slova' => [['text' => 'Ve středu nemůžu, zkus čtvrtek.'], null, SettlementOutcome::Answered],
    // Termín se mezitím změnil (nová verze): odmítnutí neprojde a zákazník nic nečeká od karty, která se neprovedla.
    'odmítnutí neprovedené' => [['option' => 'decline'], fn (mixed $test, string $appointment) => DB::connection(Connections::OWNER)->table('appointments')->where('id', $appointment)->increment('version'), SettlementOutcome::Failed],
]);

it('mluvím jen já: zákazník v tahu podržení dostal šablonu předání, po „Odmítnout“ nic dalšího a řemeslník nedostane hlášení o neodeslání', function () {
    [, $card] = heldForDecline($this);
    $turn = (string) Proposals::load($this->company, $card)->turn_id;
    $input = CompanyContext::run($this->company->id, fn () => (string) DB::table('room_messages')->where('room_id', $this->room)->where('direction', 'inbound')->orderByDesc('created_at')->value('id'));
    expect(Outbound::send($this->company, $this->room, new HandoffTemplate, InitiatedBy::Reply, $input, TurnKey::final($turn))->ok())->toBeTrue();
    Outbound::silent($this->company, (string) Outbound::roomPerson($this->company, $this->room));

    CardAnswers::answer($this->scene, $card, ['option' => 'decline']);

    expect(Proposals::load($this->company, $card)->outcome)->toBe(SettlementOutcome::Answered)
        ->and(declinedHoldTemplates($this))->toBe([])
        ->and(CardAnswers::notices($this->company))->toBe([]);
});
