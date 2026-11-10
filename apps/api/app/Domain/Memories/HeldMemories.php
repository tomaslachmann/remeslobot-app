<?php

namespace App\Domain\Memories;

use Carbon\CarbonImmutable;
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

    /**
     * Z toho, co Bára drží, jen to, co v okamžiku `$at` ještě platí: paměť s omezenou platností
     * platí jen před svým koncem. Vybavování prošlou paměť vynechá; Šuplík ji ukazuje dál.
     * Okamžik jde do dotazu s pásmem a mikrosekundami: holý objekt by vazba zapsala bez pásma
     * a čas v pásmu firmy by databáze četla jako UTC.
     *
     * @return Builder<Memory>
     */
    public static function current(MemoryAudience $audience, CarbonImmutable $at): Builder
    {
        return self::for($audience)->where(fn (Builder $valid) => $valid->whereNull('valid_until')->orWhere('valid_until', '>', $at->format('Y-m-d H:i:s.uP')));
    }
}
