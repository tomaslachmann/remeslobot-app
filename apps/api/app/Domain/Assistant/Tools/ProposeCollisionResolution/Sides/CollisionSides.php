<?php

namespace App\Domain\Assistant\Tools\ProposeCollisionResolution\Sides;

use App\Domain\Assistant\Modes\Watcher\WatcherServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr stran srážky podle stavu termínu (pod {@see WatcherServiceProvider::COLLISION_SIDES}).
 *
 * @extends NamedRegistry<CollisionSide>
 */
final class CollisionSides extends NamedRegistry
{
    protected function kind(): string
    {
        return 'Strana srážky';
    }

    protected function type(): string
    {
        return CollisionSide::class;
    }
}
