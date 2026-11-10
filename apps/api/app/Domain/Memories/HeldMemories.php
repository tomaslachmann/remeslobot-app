<?php

namespace App\Domain\Memories;

use Illuminate\Database\Eloquent\Builder;

/**
 * Co Bára drží v paměti a smí si vybavit před daným posluchačem (návrh vybavování v #285):
 * jediný dotaz, kterým se paměť čte pro model i pro API. Jinde se `Memory` nečte (hlídá
 * `tests/Arch/MemoryReadBoundaryTest.php`), takže na hranici nejde zapomenout.
 *
 * Co Bára už nedrží (`forgotten_at`: zapomenuté i nahrazené opravou), nedostane nikdo; zbytek
 * hranice říká posluchač ({@see MemoryAudience}).
 */
final class HeldMemories
{
    /**
     * @return Builder<Memory>
     */
    public static function for(MemoryAudience $audience): Builder
    {
        return $audience->hears(Memory::query()->whereNull('forgotten_at'));
    }
}
