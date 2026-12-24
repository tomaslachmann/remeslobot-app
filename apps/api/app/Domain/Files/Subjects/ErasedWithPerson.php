<?php

namespace App\Domain\Files\Subjects;

use App\Domain\Files\PersonErasure\FilesErasureStep;
use App\Domain\Files\Retention\RetentionClass;
use Illuminate\Database\Query\Builder;

/**
 * Subjekt, jehož soubory se smažou s výmazem člověka (#1569). Které to jsou, říká modul subjektu; krok výmazu
 * ({@see FilesErasureStep}) se podle druhu nevětví. Subjekt bez tohoto rozhraní (firma, doklad) výmaz nemění.
 */
interface ErasedWithPerson extends FileSubject
{
    /**
     * Omezí dotaz nad `files` na soubory, které patří lidem `$personIds`. Volá se až po krocích, které smažou jejich
     * zprávy a nepodepsané dokumenty a zahodí nepodepsané protokoly.
     *
     * @param  non-empty-list<string>  $personIds  člověk a všichni, kteří se do něj sloučili
     */
    public function whereErased(Builder $files, array $personIds): void;

    /**
     * Rozhoduje o souboru i při výmazu jeho retenční třída ({@see RetentionClass::mayDelete()})? `false` = soubor je
     * komunikace člověka: lhůta třídy omezuje jen běžné mazání, žádost o výmaz má přednost (ADR 0040).
     */
    public function keptByRetention(): bool;
}
