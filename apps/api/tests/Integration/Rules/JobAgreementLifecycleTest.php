<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\RejectedMissingAggregate;
use App\Domain\Actions\Targets\Certainty;
use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Actions\ChangeJobCustomer;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\Rules\Authorization\Execution;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\HoldTurns;
use Tests\Support\Assistant\PhoneTestMode;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\CompanyActions;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rules;

/*
 * Dohody na zakázce, když se zakázka nebo její zákazník změní (#2537). Firma má „termíny vyřizuj sama“, na zakázce
 * scény platí „zeptej se“. Úkon zná jen zákazníka: dohoda na zakázce ho smí zpřísnit, jen dokud je to jeho otevřená zakázka.
 *
 * | Situace | Úkon u zákazníka |
 * |---|---|
 * | otevřená zakázka | zeptá se |
 * | zakázka zavřená | jedná sama |
 * | zakázka přešla na jiného zákazníka | u původního jedná sama, u nového se zeptá |
 * | zákazník sloučený do jiného člověka | zeptá se u toho, kdo zůstal |
 * | jiný zákazník vymazaný | zeptá se dál |
 * | dohoda na zakázce jiné firmy | nerozhoduje |
 * | hovor, zakázku ví jen model | povolení jen na ní nestačí, s povolením u zákazníka termín platí |
 */

uses(CleanDatabase::class);

beforeEach(function () {
    Turns::registerTestModules();
    Proposals::registerTestModules();
    $this->travelTo(Appointments::at('2026-11-09 10:00'));
    $this->scene = Appointments::scene();
    $this->company = $this->scene->company;
    BlindFake::knows($this->scene->jobId, 'zakázku by Bára našla přes search_records; hledání tu test nehraje');
    $this->agree = fn (string $scope, ?string $id, string $level): string => Rules::id(Rules::agree($this->company, 'autonomy', $scope, $id, Rules::COMPOSED, ['level' => $level, 'area' => 'appointments']));
    $this->decides = fn (string $person): Execution => Rules::decide($this->company, Rules::initiatedMessage('appointments', 'appointments', true, $person, certainty: Certainty::Within))->execution;
});

afterEach(fn () => HoldTurns::repair());

it('„zeptej se“ na zakázce drží úkon zákazníka, jen dokud je to jeho otevřená zakázka', function (Closure $change, array $decisions) {
    ($this->agree)('company', null, 'act');
    ($this->agree)('job', $this->scene->jobId, 'ask');
    $other = People::create($this->company, 'Petr Dvořák', '+420602111222');
    $before = [($this->decides)($this->scene->customerId), ($this->decides)($other)];

    $change($this, $other);

    expect($before)->toBe([Execution::RequireApproval, Execution::Allow])
        ->and(array_map(fn (string $who): Execution => ($this->decides)($who === 'other' ? $other : $this->scene->customerId), array_keys($decisions)))->toBe(array_values($decisions));
})->with([
    'zavřená zakázka' => [fn (object $test) => HoldTurns::withoutOpenJob($test->scene), ['customer' => Execution::Allow]],
    'změna zákazníka' => [fn (object $test, string $other) => Appointments::ok(Jobs::asTradesman($test->company, new ChangeJobCustomer($test->scene->jobId, $other, 1))), ['customer' => Execution::Allow, 'other' => Execution::RequireApproval]],
    'sloučení' => [fn (object $test, string $other) => People::merge($test->company, $test->scene->customerId, $other), ['other' => Execution::RequireApproval]],
    'výmaz jiného člověka' => [fn (object $test, string $other) => Appointments::ok(CompanyActions::run($test->company, new ErasePerson($other), actor: Actor::tradesman($test->company->id, $test->scene->workerId))), ['customer' => Execution::RequireApproval]],
]);

it('dohoda na zakázce jiné firmy o úkonu nerozhoduje', function () {
    ($this->agree)('company', null, 'act');
    $foreign = Appointments::scene();
    Rules::id(Rules::agree($foreign->company, 'autonomy', 'job', $foreign->jobId, Rules::COMPOSED, ['level' => 'ask', 'area' => 'appointments']));

    expect(($this->decides)($this->scene->customerId))->toBe(Execution::Allow)
        ->and(fn () => ($this->agree)('job', $foreign->jobId, 'act'))->toThrow(RejectedMissingAggregate::class);
});

it('hovor: zakázku ví jen model, takže povolení jen na ní termín nepotvrdí', function (array $agreements, AppointmentState $state) {
    foreach ($agreements as [$scope, $level]) {
        ($this->agree)($scope, $scope === 'job' ? $this->scene->jobId : $this->scene->customerId, $level);
    }
    PhoneTestMode::register();
    FakeModel::swap([HoldTurns::call(HoldTurns::input(Appointments::slot('2026-11-11 09:00'), $this->scene->jobId)), Reply::withText('Hotovo.'), ReplyTurns::forcedFails()]);

    Turns::run($this->company, HoldTurns::room($this->scene), AssistantMode::Phone);
    HoldTurns::consumers();

    expect(array_map(fn ($appointment) => $appointment->state, HoldTurns::appointments($this->scene)))->toBe([$state]);
})->with([
    'jen na zakázce' => [[['job', 'act']], AppointmentState::AwaitingTradesman],
    'u zákazníka i na zakázce' => [[['person', 'act'], ['job', 'act']], AppointmentState::Agreed],
]);
