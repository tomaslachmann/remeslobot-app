<?php

namespace App\Domain\AccessGrants\Kinds\Notifications;

use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\Actions\ActionContext;

/** Oznámení telefonu: patří členovi, který je dal. Jediný přístup, o který žádá seznámení. */
final readonly class NotificationsAccess implements AccessKind
{
    public const string NAME = 'notifications';

    public function name(): string
    {
        return self::NAME;
    }

    public function holder(string $userId): string
    {
        return $userId;
    }

    /**
     * TODO(#515): push tokeny zařízení člena (`devices.push_token`) mění PR #2094; jejich smazání
     * po odebrání oznámení dodělat až s ním, ať se dvě změny `devices` nepotkají.
     */
    public function forget(ActionContext $context, ?string $holder): void {}
}
