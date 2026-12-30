<?php

use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

function replayAssignmentUrl(string $companyId, string $roomId): string
{
    return "/api/companies/{$companyId}/rooms/{$roomId}/assignment";
}

it('opakování respektuje změnu oprávnění a přesunuté či změněné zprávy', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $kept = Rooms::receive($company, new IncomingMessage('sms', 'test', 'kept', 'zůstane', conversationKey: 'replay'));
    $moved = Rooms::receive($company, new IncomingMessage('sms', 'test', 'moved', 'přesune se', conversationKey: 'replay'));
    $key = (string) Str::uuid7();
    $url = replayAssignmentUrl($company->id, $kept->roomId);
    $send = fn () => $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)->postJson($url, ['person_id' => $person]);
    $send()->assertOk()->assertJsonPath('moved_count', 2);
    $other = Rooms::hiddenCall($company, 'other');
    $movedRows = DB::connection(Connections::OWNER)->table('room_messages')->where('id', $moved->messageId)->update(['room_id' => $other->roomId]);
    $replay = $send()->assertOk();
    expect($movedRows)->toBe(1)->and(array_column($replay->json('unanswered_messages'), 'id'))->toBe([$kept->messageId])->and($replay->json('moved_count'))->toBe(2);
    // Opakování načítá aktuální text, nikoli uloženou kopii.
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $kept->messageId)->update(['body' => 'ZMENENO']);
    expect(array_column($send()->json('unanswered_messages'), 'body'))->toBe(['ZMENENO']);
    $demotedRows = DB::connection(Connections::OWNER)->table('memberships')->where('company_id', $company->id)->where('user_id', $owner['user']->id)->update(['role' => 'member']);
    $replayAsMember = $send();
    expect($demotedRows)->toBe(1);
    $replayAsMember->assertNotFound();
    expect($replayAsMember->getContent())->not->toContain('ZMENENO');
    $this->flushHeaders();
    $this->withToken($owner['token'])->postJson("/api/companies/{$company->id}/rooms/{$kept->roomId}/messages", ['text' => 'x'])->assertUnprocessable();
});

it('přepočet zdržených zpráv a přiřazení doběhnou bez cyklu', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::window($company, array_fill_keys([1, 2, 3, 4, 5], InitiationWindow::DAYTIME) + [6 => [], 7 => []]);
    $tradesman = Outbound::tradesman($company);
    $customer = Outbound::customer($company, 'sms');
    $person = $customer['person'];
    $hidden = Rooms::hiddenCall($company, null, 'skryta');
    $held = [];
    $owner = DB::connection(Connections::OWNER);
    foreach ([$customer['room'], $hidden->roomId] as $index => $room) {
        $id = (string) Str::uuid7();
        $held[] = $id;
        $owner->table('room_messages')->insert([
            'id' => $id, 'company_id' => $company->id, 'room_id' => $room, 'direction' => 'outbound', 'author_kind' => 'assistant',
            'channel' => 'sms', 'body' => 'zdržená', 'status' => 'queued', 'initiated_by' => 'assistant',
            'dispatch_after' => now(), 'held_until' => now()->addDays(60), 'local_date' => '2026-11-05', 'send_window' => 'weekends',
            'reply_to_id' => null, 'attempt' => 1, 'idempotency_key' => 'held-'.$index,
        ]);
    }
    $personKey = TransactionLock::key('room', "{$company->id}:person:{$person}");
    $roomKey = TransactionLock::key('room', "{$company->id}:room:{$hidden->roomId}");
    $processes = [];
    try {
        // Simulace souběžného příjmu, který drží person:P.
        $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$personKey]);
        try {
            $processes[] = AppProcess::start(<<<'CODE'
                Illuminate\Support\Facades\DB::statement("set application_name = 'held_release'");
                $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), new App\Domain\Rooms\Outbound\Settings\SetWeekendReminders(true));
                echo json_encode([$result->outcome->value, $result->reason]);
                CODE, [$company->id, $tradesman->id]);
            AppProcess::waitUntilBlocked('held_release', 1, $processes, seconds: null);

            $processes[] = AppProcess::start(<<<'CODE'
                Illuminate\Support\Facades\DB::statement("set application_name = 'room_assign'");
                $result = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), new App\Domain\Rooms\Actions\AssignRoom($argv[2], $argv[3]));
                echo json_encode([$result->outcome->value, $result->data, $result->reason]);
                CODE, [$company->id, $hidden->roomId, $person]);
            AppProcess::waitUntilBlocked('room_assign', 1, $processes, seconds: null);
            $free = $owner->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [$roomKey]);
            if ($free) {
                $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$roomKey]);
            }
        } finally {
            $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$personKey]);
        }

        // Po odemčení mohou oba procesy doběhnout, nebo PostgreSQL ohlásí skutečný cyklus.
        foreach ($processes as $process) {
            $process->wait();
            expect($process->isSuccessful())->toBeTrue(AppProcess::output($process))
                ->and(json_decode(trim($process->getOutput()), true)[0] ?? null)->toBe('ok', AppProcess::output($process));
        }
        expect($free)->toBeTrue('Přiřazení při čekání na nastavení drželo zámek místnosti.');
    } finally {
        AppProcess::stop($processes);
    }
    $rows = $owner->table('room_messages')->whereIn('id', $held)->get(['id', 'room_id', 'held_until']);
    expect($rows)->toHaveCount(2);
    foreach ($rows as $row) {
        // Procesy mají skutečné hodiny: nový čas je teď, nebo nejbližší začátek doby zpráv, vždycky dřív než původní za 60 dní.
        expect($row->room_id)->toBe($customer['room'])->and(now()->addDays(14)->gte($row->held_until))->toBeTrue();
    }
});
