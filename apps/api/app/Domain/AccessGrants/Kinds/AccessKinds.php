<?php

namespace App\Domain\AccessGrants\Kinds;

use App\Domain\AccessGrants\AccessGrantsServiceProvider;
use App\Domain\Actions\Rejection;
use App\Support\Registry\NamedRegistry;
use Throwable;

/**
 * Registr druhů přístupu (pod {@see AccessGrantsServiceProvider::KINDS}). Druh přichází ze vstupu
 * (adresa, nástroj parťáka), proto neznámý druh je odmítnutí.
 *
 * @extends NamedRegistry<AccessKind>
 */
final class AccessKinds extends NamedRegistry
{
    public const string UNKNOWN = 'unknown_access_kind';

    protected function kind(): string
    {
        return 'Druh přístupu';
    }

    protected function type(): string
    {
        return AccessKind::class;
    }

    protected function missing(string $name): Throwable
    {
        return new Rejection(self::UNKNOWN, "Přístup {$name} neznám.");
    }
}
