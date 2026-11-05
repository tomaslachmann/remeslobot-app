<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\SetPhoneRegion;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;

uses(CleanDatabase::class);

it('změna regionu nepřepíše vlastní telefonní čísla uživatelů firmy', function () {
    [$company] = Companies::two();
    $owner = Companies::user();
    $member = Companies::user();
    Companies::addMember($company, $owner);
    Companies::addMember($company, $member, 'member');
    $db = DB::connection(Connections::OWNER);
    foreach ([[$owner->id, '+420777123456'], [$member->id, '+421905123456']] as [$userId, $phone]) {
        $db->table('user_identities')->insert([
            'id' => (string) Str::uuid7(), 'user_id' => $userId, 'kind' => 'phone', 'identifier' => $phone,
        ]);
    }

    $result = app(Actions::class)->run(Actor::tradesman($company->id, $owner->id), new SetPhoneRegion('SK', 1));
    expect($result->ok())->toBeTrue()
        ->and($db->table('user_identities')->where('user_id', $owner->id)->value('identifier'))->toBe('+420777123456')
        ->and($db->table('user_identities')->where('user_id', $member->id)->value('identifier'))->toBe('+421905123456');
});
