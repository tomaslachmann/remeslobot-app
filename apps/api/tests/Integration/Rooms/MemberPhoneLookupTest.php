<?php

use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

it('neověřené číslo člena filtr členů nespustí, ověřené ano', function () {
    [$company] = Companies::two();
    $member = Companies::user();
    Companies::addMember($company, $member, 'member');
    foreach (['+420602111222' => null, '+420602333444' => now()] as $phone => $verifiedAt) {
        DB::connection(Connections::OWNER)->table('user_identities')->insert([
            'id' => (string) Str::uuid7(), 'user_id' => $member->id, 'kind' => 'phone',
            'identifier' => $phone, 'verified_at' => $verifiedAt,
        ]);
    }

    $unverified = Rooms::sms($company, '602 111 222');
    $verified = Rooms::sms($company, '602 333 444');

    // Jinak by cizí neověřené číslo u účtu člena zahazovalo zprávy zákazníka.
    expect($unverified->excludedBy)->toBeNull()
        ->and(People::load($company, (string) $unverified->senderPersonId)['roles'])->toBe(['customer'])
        ->and($verified->excludedBy)->toBe('team_member')
        ->and(People::count($company))->toBe(1);
});
