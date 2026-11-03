<?php

use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\Rooms;

it('přílohy a objekty nepřekračují hranici firmy', function () {
    [$first, $second] = Firmy::dve();
    $message = Rooms::sms($first, '777123456');
    $objectId = (string) Str::uuid7();
    $fileId = (string) Str::uuid7();
    People::run($second, new VlozRadek('file_objects', [
        'id' => $objectId, 'company_id' => $second->id,
        'storage_key' => $second->id.'/aa/aa/'.str_repeat('a', 64), 'sha256' => str_repeat('a', 64), 'mime' => 'image/jpeg',
    ]));
    People::run($second, new VlozRadek('files', [
        'id' => $fileId, 'company_id' => $second->id, 'object_id' => $objectId,
        'subject_type' => 'person', 'subject_id' => (string) Str::uuid7(), 'retention_class' => 'communication', 'origin' => 'incoming', 'scan_status' => 'pending',
    ]));

    expect(CompanyContext::run($first->id, fn () => DB::table('files')->where('id', $fileId)->exists()))->toBeFalse()
        ->and(fn () => People::run($first, new VlozRadek('attachments', [
            'id' => (string) Str::uuid7(), 'company_id' => $first->id, 'message_id' => $message->messageId, 'file_id' => $fileId,
        ])))->toThrow(QueryException::class);
});
