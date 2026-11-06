<?php

use App\Support\Database\TransactionLock;
use App\Support\Tenancy\Connections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

it('souběžné doručení téže zprávy čeká na první, takže se neuloží dvakrát', function () {
    [$a] = Companies::two();
    $lock = TransactionLock::key('inbound_message', "{$a->id}:telnyx:telnyx-msg-1");

    // Druhé spojení drží zámek zprávy, jako by ji souběžné doručení ještě ukládalo.
    DB::connection(Connections::OWNER)->select('select pg_advisory_lock(hashtextextended(?, 0))', [$lock]);
    DB::statement("set lock_timeout = '200ms'");

    try {
        expect(fn () => Rooms::sms($a, '+420 731 000 111', id: 'telnyx-msg-1'))->toThrow(QueryException::class, 'lock timeout')
            // Jiná zpráva nečeká.
            ->and(Rooms::sms($a, '+420 731 000 111', id: 'telnyx-msg-2')->duplicate)->toBeFalse();
    } finally {
        DB::statement('reset lock_timeout');
        DB::connection(Connections::OWNER)->select('select pg_advisory_unlock(hashtextextended(?, 0))', [$lock]);
    }

    $first = Rooms::sms($a, '+420 731 000 111', id: 'telnyx-msg-1');

    expect($first->duplicate)->toBeFalse()
        ->and(Rooms::sms($a, '+420 731 000 111', id: 'telnyx-msg-1')->messageId)->toBe($first->messageId)
        ->and(People::count($a, 'room_messages'))->toBe(2)
        ->and(People::count($a, 'rooms'))->toBe(1);
});
