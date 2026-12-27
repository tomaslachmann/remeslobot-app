<?php

namespace App\Domain\AccessGrants\Kinds\Notifications;

use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\GrantsOnCard;
use App\Domain\Actions\ActionContext;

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
     * Server z oznámení nedrží data, která by parťák přístupem dostal: oprávnění oznámení drží OS a push token
     * patří zařízení, ne firmě (`devices` jsou po uživateli napříč firmami). Vypínač v Účtu jen otevře nastavení
     * telefonu (rozhodnutí orchestrátora 17. 12. 2026).
     */
    public function forget(ActionContext $context, ?string $holder): void {}
}
