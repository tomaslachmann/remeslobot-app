<?php

namespace App\Domain\Memories;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Co Bára drží v paměti a smí si vybavit před daným posluchačem (návrh vybavování v #285):
 * jediný dotaz, kterým se paměť čte pro model i pro API. Jinde se `Memory` nečte (hlídá
 * `tests/Arch/MemoryReadBoundaryTest.php`), takže na hranici nejde zapomenout.
 *
 * Co Bára už nedrží (`forgotten_at`: zapomenuté i nahrazené opravou), nedostane nikdo; jen export dat
 * firmy z toho má kostru ({@see self::forExport()}). Zbytek hranice říká posluchač ({@see MemoryAudience}).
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

    /**
     * Paměť pro export dat firmy (#1621), i ta, kterou Bára už nedrží: z té je tu jen kostra. Text jí vyprázdní už dotaz
     * (ADR 0040), i když ho starší znění v databázi ještě má, takže ho volající vydat nemůže. Sloupce jsou vyjmenované:
     * odkaz na zdroj a záznam příkazu do exportu nepatří.
     *
     * @return Builder<Memory>
     */
    public static function forExport(): Builder
    {
        return MemoryAudience::everyMember()->hears(Memory::query())
            ->select(['id', 'kind', 'subject_type', 'person_id', 'job_id', 'user_id', 'origin', 'about_money', 'created_at', 'valid_until', 'forgotten_at', 'supersedes_id'])
            ->selectRaw('case when forgotten_at is null then text end as text');
    }
}
