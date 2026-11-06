<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\AppProcess;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CleanDatabase::class);
beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/** @return array{Company, string, string, string, string} */
function queueRaceScene(): array
{
    [$company] = Companies::two();
    Outbound::at('2026-11-03 10:00');
    $person = People::create($company, 'Jana', '+420731000111');
    $target = Rooms::sms($company, '+420731000111', 'Jana');
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'hidden', 'H', conversationKey: 'race'));

    return [$company, $person, $source->roomId, $target->roomId, $source->messageId];
}

/** Simuluje commit přiřazení, zatímco jiný proces čeká na původní místnost. */
function queueRace(string $script, Company $company, string $person, string $source, string $target, string $id): string
{
    $owner = DB::connection(Connections::OWNER);
    $sourceKey = TransactionLock::key('room', $company->id.':conversation:sms:'.hash('sha256', 'race'));
    $targetKey = TransactionLock::key('room', "{$company->id}:person:{$person}");
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$sourceKey]);
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$targetKey]);
    $process = AppProcess::start($script, [$company->id, $source, $id]);
    try {
        AppProcess::waitUntilBlocked('assignment_queue_race', 1, [$process]);
        $owner->table('room_messages')->where('room_id', $source)->update(['origin_room_id' => $source, 'room_id' => $target, 'excluded_from_turn' => true]);
        $owner->table('rooms')->where('id', $source)->update(['assigned_room_id' => $target]);
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$sourceKey]);
        AppProcess::waitUntil(function () use ($owner, $sourceKey) {
            $free = $owner->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [$sourceKey]);
            if ($free) {
                $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$sourceKey]);
            }

            return ! $free;
        }, [$process], 'Proces nezamkl zdrojovou místnost');
        AppProcess::waitUntilBlocked('assignment_queue_race', 1, [$process]);
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$sourceKey]);
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$targetKey]);
    }
    $process->wait();
    expect($process->isSuccessful())->toBeTrue($process->getErrorOutput());

    return trim($process->getOutput());
}

it('zařazení po souběžném přiřazení načte změnu a počká na zámek cíle', function () {
    [$company, $person, $source, $target, $input] = queueRaceScene();
    $script = <<<'CODE'
        Illuminate\Support\Facades\DB::statement("set application_name = 'assignment_queue_race'");
        $action = new App\Domain\Rooms\Outbound\Actions\QueueMessage($argv[2], 'sms', $argv[3], 'odpověď', App\Domain\Rooms\InitiatedBy::Reply, true, 'queue-race', 'company');
        $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), $action);
        echo $result->data['room_id'] ?? $result->outcome->value;
        CODE;
    expect(queueRace($script, $company, $person, $source, $target, $input))->toBe($target);
});

it('převzetí po souběžném přiřazení načte změnu a počká na zámek cíle', function () {
    [$company, $person, $source, $target, $input] = queueRaceScene();
    $message = Outbound::queued($company, Outbound::send($company, $source, new HandoffTemplate, InitiatedBy::Reply, $input));
    $script = <<<'CODE'
        Illuminate\Support\Facades\DB::statement("set application_name = 'assignment_queue_race'");
        $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), new App\Domain\Rooms\Outbound\Actions\ClaimMessage($argv[3]));
        echo $result->data['outcome'] ?? $result->outcome->value;
        CODE;
    expect(queueRace($script, $company, $person, $source, $target, $message->id))->toBe('dispatching')
        ->and(Outbound::message($company, $message->id)->room_id)->toBe($target);
});
