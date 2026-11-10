<?php

namespace App\Domain\Memories\Traces;

use App\Domain\Actions\Action;
use App\Domain\Actions\ForgettableRecordInput;
use App\Domain\Memories\Actions\ForgetMemory;
use App\Domain\Memories\MemoriesServiceProvider;
use App\Domain\Memories\MemoryOrigin;
use App\Support\Registry\Named;

/**
 * Stopa paměti mimo paměť samu: místo, odkud Bára paměť má a kde její slova leží dál (otázka
 * řemeslníkovi u poznámky od zákazníka, #907). Když řemeslník nechá paměť zapomenout, musí
 * slova zmizet i tam (zakladatel 9. 11. 2026: „Paměť a vstup příkazu“, u poznámky od zákazníka
 * i obsah návrhu).
 *
 * Stopa je modul toho, komu místo patří, registrovaný pod {@see MemoriesServiceProvider::TRACES};
 * jméno je původ paměti ({@see MemoryOrigin}), jehož stopu uklízí. Paměť tak o cizích modulech
 * neví a {@see ForgetMemory} se podle původu nevětví.
 */
interface MemoryTrace extends Named
{
    /**
     * Vyprázdní slova paměti v místě, na které ukazuje `origin_ref` paměti. Volá se uvnitř akce
     * zapomenutí, ve firmě a transakci této akce. Místo, které už neexistuje nebo stopě nepatří,
     * nechá být.
     *
     * Záznamy příkazů, jejichž vstup slova nese také, jen vrátí: vyprázdní je modul paměti
     * ({@see ForgettableRecordInput}). `result` jsou pole výsledku záznamu, která se mají
     * přepsat, protože se ze slov dají odvodit (otisk obsahu).
     *
     * @return list<array{invocation: string, type: class-string<Action>, result: array<string, mixed>}>
     */
    public function erase(string $originRef): array;
}
