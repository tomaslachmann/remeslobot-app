<?php

namespace App\Domain\Proposals\PersonErasure\References;

use App\Domain\Proposals\PersonErasure\ProposalsErasureStep;
use App\Domain\Proposals\Subjects\SubjectsOfPersons;
use App\Support\Registry\Named;

/**
 * Věc, na kterou karta odkazuje jen svým ID a která přitom patří člověku (#296 díl C): nabídka, doklad, platba. Karta
 * v rozhovoru řemeslníka („Zapsat platbu faktury…“, „Poslat nabídku…“) nese ve vstupu příkazu jen ID té věci a jméno
 * zákazníka ve větě; bez tohoto modulu by ji {@see ProposalsErasureStep} nenašel. Subjekty návrhů říkají totéž samy
 * ({@see SubjectsOfPersons}). Nová věc člověka, na kterou karty odkazují, je nový modul pod {@see CardReferences::TAG}.
 */
interface CardReference extends Named
{
    /**
     * ID věcí tohoto druhu ve firmě z kontextu, které patří lidem `$personIds`.
     *
     * @param  non-empty-list<string>  $personIds
     * @return list<string>
     */
    public function idsOfPersons(array $personIds): array;
}
