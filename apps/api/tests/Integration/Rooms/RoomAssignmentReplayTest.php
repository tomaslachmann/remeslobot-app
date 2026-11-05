<?php

use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\AppProcess;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CistaDatabaze::class);

function replayAssignmentUrl(string $c, string $r): string
{
    return "/api/companies/{$c}/rooms/{$r}/assignment";
}

it('opakování respektuje změnu oprávnění a přesunuté či změněné zprávy', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Firmy::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $a = Rooms::receive($company, new IncomingMessage('sms', 'test', 'a', 'AAA', conversationKey: 'k'));
    $b = Rooms::receive($company, new IncomingMessage('sms', 'test', 'b', 'BBB', conversationKey: 'k'));
    $key = (string) Str::uuid7();
    $url = replayAssignmentUrl($company->id, $a->roomId);
    $send = fn () => $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)->postJson($url, ['person_id' => $person]);
    $send()->assertOk()->assertJsonPath('moved_count', 2);
    $other = Rooms::hiddenCall($company, 'other');
    $n = DB::connection(Connections::OWNER)->table('room_messages')->where('id', $b->messageId)->update(['room_id' => $other->roomId]);
    $third = $send()->assertOk();
    expect($n)->toBe(1)->and(array_column($third->json('unanswered_messages'), 'id'))->toBe([$a->messageId])->and($third->json('moved_count'))->toBe(2);
    // Opakování načítá aktuální text, nikoli uloženou kopii.
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $a->messageId)->update(['body' => 'ZMENENO']);
    expect(array_column($send()->json('unanswered_messages'), 'body'))->toBe(['ZMENENO']);
    $n = DB::connection(Connections::OWNER)->table('memberships')->where('company_id', $company->id)->where('user_id', $owner['user']->id)->update(['role' => 'member']);
    $r = $send();
    expect($n)->toBe(1);
    $r->assertNotFound();
    expect($r->getContent())->not->toContain('ZMENENO');
    $this->flushHeaders();
    $w = $this->withToken($owner['token'])->postJson("/api/companies/{$company->id}/rooms/{$a->roomId}/messages", ['text' => 'x']);
    $w->assertUnprocessable();
});

it('uvolnění zdržených zpráv a přiřazení doběhnou bez cyklu', function () {
    $company = Firmy::vytvor('Hájek podlahy');
    Outbound::window($company, array_fill_keys([1, 2, 3, 4, 5], InitiationWindow::DAYTIME) + [6 => [], 7 => []]);
    $tradesman = Outbound::tradesman($company);
    $customer = Outbound::customer($company, 'sms');
    $person = $customer['person'];
    $hidden = Rooms::hiddenCall($company, null, 'skryta');
    $held = [];
    $owner = DB::connection(Connections::OWNER);
    foreach ([$customer['room'], $hidden->roomId] as $i => $room) {
        $id = (string) Str::uuid7();
        $held[] = $id;
        $owner->table('room_messages')->insert([
            'id' => $id, 'company_id' => $company->id, 'room_id' => $room, 'direction' => 'outbound', 'author_kind' => 'assistant',
            'channel' => 'sms', 'body' => 'zdržená', 'status' => 'queued', 'initiated_by' => 'assistant',
            'dispatch_after' => now(), 'held_until' => now()->addDay(), 'local_date' => '2026-11-05', 'send_window' => 'weekends',
            'reply_to_id' => null, 'attempt' => 1, 'idempotency_key' => 'probe-'.$i,
        ]);
    }
    $personKey = TransactionLock::key('room', "{$company->id}:person:{$person}");
    $roomKey = TransactionLock::key('room', "{$company->id}:room:{$hidden->roomId}");
    // Simulace souběžného příjmu, který drží person:P.
    $owner->select('select pg_advisory_lock(hashtextextended(?, 0))', [$personKey]);
    $release = AppProcess::start(<<<'CODE'
        Illuminate\Support\Facades\DB::statement("set application_name = 'c1_release'");
        $r = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::tradesman($argv[1], $argv[2]), new App\Domain\Rooms\Outbound\Settings\SetWeekendReminders(true));
        echo json_encode([$r->outcome->value, $r->data['released'] ?? null, $r->reason]);
        CODE, [$company->id, $tradesman->id]);
    try {
        AppProcess::waitUntilBlocked('c1_release', 1, [$release]);
        $assign = AppProcess::start(<<<'CODE'
            Illuminate\Support\Facades\DB::statement("set application_name = 'c1_assign'");
            $r = app(App\Domain\Actions\Actions::class)->run(App\Domain\Actions\Actor::system($argv[1]), new App\Domain\Rooms\Actions\AssignRoom($argv[2], $argv[3]));
            echo json_encode([$r->outcome->value, $r->data, $r->reason]);
            CODE, [$company->id, $hidden->roomId, $person]);
        AppProcess::waitUntilBlocked('c1_assign', 1, [$assign]);
        $free = $owner->scalar('select pg_try_advisory_lock(hashtextextended(?, 0))', [$roomKey]);
        if ($free) {
            $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$roomKey]);
        }
        expect($free)->toBeTrue();
    } finally {
        $owner->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$personKey]);
    }
    $release->wait();
    $assign->wait();
    expect(json_decode(trim($release->getOutput()), true)[0])->toBe('ok')
        ->and(json_decode(trim($assign->getOutput()), true)[0])->toBe('ok');
    $rows = $owner->table('room_messages')->whereIn('id', $held)->get(['id', 'room_id', 'held_until']);
    expect($rows)->toHaveCount(2);
    foreach ($rows as $row) {
        expect($row->room_id)->toBe($customer['room'])->and($row->held_until)->toBeNull();
    }
    expect($release->isSuccessful())->toBeTrue()->and($assign->isSuccessful())->toBeTrue();
});
