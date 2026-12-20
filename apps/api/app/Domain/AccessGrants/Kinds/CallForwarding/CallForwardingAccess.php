<?php

namespace App\Domain\AccessGrants\Kinds\CallForwarding;

use App\Domain\AccessGrants\Kinds\AccessKind;
use App\Domain\AccessGrants\Kinds\HoldsNoData;
use App\Domain\Actions\ActionContext;

/**
 * Přesměrování hovorů: patří firmě, ne telefonu. Přesměrování se nastavuje u operátora, server z něj
 * žádná data nedrží, takže po odebrání není co mazat.
 */
final readonly class CallForwardingAccess implements AccessKind, HoldsNoData
{
    public const string NAME = 'call_forwarding';

    public function name(): string
    {
        return self::NAME;
    }

    public function holder(string $userId): ?string
    {
        return null;
    }

    public function forget(ActionContext $context, ?string $holder): void {}
}
