<?php

namespace Tests\Support\Contacts;

use App\Domain\AccessGrants\Actions\GrantAccess;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;

/** Přístup ke kontaktům, který člen povolil: bez něj server synchronizaci nepřijme (#1636). */
final class ContactsGrant
{
    public static function give(string $company, string $user): void
    {
        $result = app(Actions::class)->run(Actor::tradesman($company, $user), new GrantAccess('contacts'));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    }
}
