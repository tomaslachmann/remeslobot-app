<?php

namespace App\Domain\Papers\Content\Blocks;

use App\Domain\Papers\PapersServiceProvider;
use App\Support\Registry\Named;

/**
 * Druh bloku v obsahu dokumentu (CONTEXT: Dokument, #2285): nadpis, odstavec, seznam, tabulka, fotky. Blok nezná
 * výstupní formát; jak vypadá v PDF, Wordu nebo Excelu, řeknou moduly formátů. Modul leží v podsložce
 * `Blocks/<Druh>` a registruje se pod {@see PapersServiceProvider::BLOCK_TYPES}; jádro se podle druhu nevětví.
 */
interface PaperBlockType extends Named
{
    /** JSON Schema slotů bloku (`{"type": "object", …}`); sloty navíc nebo jiného tvaru jsou odmítnutí. */
    public function schema(): string;

    /**
     * Co na slotech podle schématu ještě nesedí a schéma to vyjádřit neumí; `null` = nic.
     *
     * @param  array<string, mixed>  $slots  sloty, které schématu odpovídají
     */
    public function violation(array $slots): ?string;

    /**
     * Soubory, na které blok odkazuje (fotky): obsah ověří, že patří k dokumentu.
     *
     * @param  array<string, mixed>  $slots  sloty, které schématu odpovídají
     * @return list<string>
     */
    public function fileIds(array $slots): array;
}
