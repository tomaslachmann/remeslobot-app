<?php

use App\Domain\Company\Company;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\Limit\LimitQuestion;
use App\Domain\Rooms\RoomMessage;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Strop zahajovaných zpráv drží i v souběhu (#36): dvě převzetí zpráv téže místnosti ve dvou
 * procesech se pod zámkem místnosti spočítají za sebou, takže třetí odeslaná zpráva je jen
 * jedna. Bez zámku by odešly obě.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('dvě souběžná převzetí nad posledním místem ve stropu: odejde jedna zpráva, druhá se stáhne', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    foreach (range(1, 2) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2026-11-03 10:01');
    $racing = array_map(fn () => Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant)), range(1, 2));

    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('room', "{$a->id}:person:{$customer['person']}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    $processes = [];
    try {
        $script = <<<'PHP'
            $now = Carbon\CarbonImmutable::parse('2026-11-03 10:05', 'Europe/Prague');
            Carbon\Carbon::setTestNow($now);
            Carbon\CarbonImmutable::setTestNow($now);
            Illuminate\Support\Facades\DB::statement("set application_name = 'outbound_limit_test'");
            app(App\Domain\Rooms\Outbound\Dispatch\Dispatcher::class)->dispatchQueued($argv[1], $argv[2]);
            PHP;
        foreach ($racing as $message) {
            $processes[] = AppProcess::start($script, [$a->id, $message->id]);
        }
        AppProcess::waitUntilBlocked('outbound_limit_test', 2, $processes);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
    }
    $statuses = array_map(fn ($message) => Outbound::message($a, $message->id)->status?->value.':'.Outbound::message($a, $message->id)->status_reason, $racing);
    sort($statuses);

    expect($statuses)->toBe(['sent:', 'withdrawn:initiated_limit']);
});

it('dvě souběžná stažení stropem téhož dne v jedné místnosti založí jedinou kartu', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    foreach (range(1, 5) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2026-11-03 10:01');
    $withdrawn = array_values(array_filter(Outbound::outgoing($a, $customer['room']), fn ($message) => $message->status === OutboundStatus::Withdrawn));
    expect($withdrawn)->toHaveCount(2);

    askConcurrently($a, $customer['room'], [[$withdrawn[0]->id, '2026-11-03'], [$withdrawn[1]->id, '2026-11-03']]);

    expect(Outbound::proposals($a))->toHaveCount(1);
});

it('dvě souběžná stažení stropem z různých dnů nechají v místnosti otevřenou jedinou kartu, tu novější', function () {
    [$a, $customer, $withdrawn] = limitCardRoom();

    askConcurrently($a, $customer['room'], [[$withdrawn[0]->id, '2026-11-03'], [$withdrawn[1]->id, '2026-11-04']]);

    $open = openLimitCards($a);
    expect($open)->toHaveCount(1)
        ->and($open[0]->payload['local_date'])->toBe('2026-11-04')
        ->and($open[0]->payload['withdrawal']['message_id'])->toBe($withdrawn[1]->id);
});

it('řemeslník odpoví na včerejší kartu souběžně s jejím nahrazením: nová karta vznikne a konzument nespadne', function () {
    [$a, $customer, $withdrawn] = limitCardRoom();
    $ask = fn (string $day) => CompanyContext::run($a->id, fn () => app(LimitQuestion::class)->ask(RoomMessage::query()->findOrFail($withdrawn[0]->id), 1, 'initiated_limit', $day));
    $yesterday = $ask('2026-11-03')->data['proposal_id'];

    $owner = DB::connection(Connections::OWNER);
    $owner->beginTransaction();
    try {
        $owner->select('select id from proposals where id = ? for update', [$yesterday]);
        $process = AppProcess::start(<<<'PHP'
            use App\Domain\Rooms\Outbound\Questions\Limit\LimitQuestion;
            use App\Domain\Rooms\RoomMessage;
            use App\Support\Tenancy\CompanyContext;
            use Illuminate\Support\Facades\DB;
            DB::statement("set application_name = 'limit_replace_test'");
            CompanyContext::run($argv[1], fn () => DB::transaction(fn () => app(LimitQuestion::class)->ask(RoomMessage::query()->findOrFail($argv[2]), 1, 'initiated_limit', '2026-11-04')));
            PHP, [$a->id, $withdrawn[1]->id]);
        AppProcess::waitUntilBlocked('limit_replace_test', 1, [$process]);
        $owner->table('proposals')->where('id', $yesterday)->update(['status' => 'answered', 'answer' => '{"text":"Dobře."}', 'answered_at' => now()]);
        $owner->commit();
    } catch (Throwable $e) {
        $owner->rollBack();

        throw $e;
    }
    $process->wait();
    expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));

    $open = openLimitCards($a);
    expect($open)->toHaveCount(1)
        ->and($open[0]->payload['local_date'])->toBe('2026-11-04');
    expect(collect(Outbound::proposals($a))->firstWhere('id', $yesterday)->status)->toBe(ProposalStatus::Answered);
});

it('opožděné stažení ze 3. 11. kartu ze 4. 11. nenahradí a druhá karta nevznikne', function () {
    [$a, , $withdrawn] = limitCardRoom();
    $ask = fn (string $messageId, string $day) => CompanyContext::run($a->id, fn () => DB::transaction(fn () => app(LimitQuestion::class)->ask(RoomMessage::query()->findOrFail($messageId), 1, 'initiated_limit', $day)));
    $card = $ask($withdrawn[0]->id, '2026-11-04')->data['proposal_id'];

    expect($ask($withdrawn[1]->id, '2026-11-03'))->toBeNull();

    $open = openLimitCards($a);
    expect($open)->toHaveCount(1)
        ->and($open[0]->id)->toBe($card)
        ->and(Outbound::proposals($a))->toHaveCount(1);
});

/** Místnost po dni, kdy strop stáhl dvě zprávy; karty si test zakládá sám. */
function limitCardRoom(): array
{
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');
    foreach (range(1, 5) as $ignored) {
        Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant);
    }
    Outbound::dispatch('2026-11-03 10:01');

    return [$a, $customer, array_values(array_filter(Outbound::outgoing($a, $customer['room']), fn ($message) => $message->status === OutboundStatus::Withdrawn))];
}

function openLimitCards(Company $company): array
{
    return array_values(array_filter(Outbound::proposals($company), fn ($proposal) => $proposal->status === ProposalStatus::Pending && $proposal->payload['kind'] === 'initiated_limit'));
}

/**
 * Otázky po stropu `[ID zprávy, den]` souběžně ve dvou procesech: druhé spojení drží zámek karty
 * místnosti, dokud nečekají oba, jako by souběžné stažení ještě běželo.
 *
 * @param  list<array{string, string}>  $asks
 */
function askConcurrently(Company $company, string $roomId, array $asks): void
{
    $owner = DB::connection(Connections::OWNER);
    $key = TransactionLock::key('outbound_limit_question', "{$company->id}:{$roomId}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$key]);
    $processes = [];
    try {
        $script = <<<'PHP'
            use App\Domain\Rooms\Outbound\Questions\Limit\LimitQuestion;
            use App\Domain\Rooms\RoomMessage;
            use App\Support\Tenancy\CompanyContext;
            use Illuminate\Support\Facades\DB;
            DB::statement("set application_name = 'limit_question_test'");
            CompanyContext::run($argv[1], fn () => DB::transaction(fn () => app(LimitQuestion::class)->ask(RoomMessage::query()->findOrFail($argv[2]), 1, 'initiated_limit', $argv[3])));
            PHP;
        foreach ($asks as [$messageId, $day]) {
            $processes[] = AppProcess::start($script, [$company->id, $messageId, $day]);
        }
        AppProcess::waitUntilBlocked('limit_question_test', 2, $processes);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
    }
    foreach ($processes as $process) {
        $process->wait();
        expect($process->isSuccessful())->toBeTrue(AppProcess::output($process));
    }
}
