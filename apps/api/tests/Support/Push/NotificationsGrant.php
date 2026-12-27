<?php

namespace Tests\Support\Push;

use App\Domain\AccessGrants\Actions\GrantAccess;
use App\Domain\AccessGrants\Kinds\Notifications\NotificationsAccess;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;

/** Přístup k oznámením, který člen povolil v telefonu: bez něj push nejde (#304). */
final class NotificationsGrant
{
    public static function give(string $companyId, string $userId): void
    {
        $result = app(Actions::class)->run(Actor::tradesman($companyId, $userId), new GrantAccess(NotificationsAccess::NAME));
        expect($result->ok())->toBeTrue($result->reason ?? '');
    }
}
