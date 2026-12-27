<?php

namespace App\Domain\AccessGrants\Kinds\Notifications;

use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\GrantsOnCard;
use App\Domain\Actions\ActionContext;
use App\Domain\Push\PushDevices;

/** Oznámení telefonu: patří členovi, který je dal. Jediný přístup, o který žádá seznámení, a to kartou nabídky (#304). */
final readonly class NotificationsAccess implements AccessKind, GrantsOnCard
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
     * Není co smazat: z oznámení parťák žádná data nedostal a push token patří zařízení, ne firmě (`devices` jsou po
     * uživateli napříč firmami). Odebrání zastaví push samo: {@see PushDevices} posílá jen s uděleným přístupem (#304).
     */
    public function forget(ActionContext $context, ?string $holder): void {}
}
