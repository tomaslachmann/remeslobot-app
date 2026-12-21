<?php

namespace App\Domain\Drawer\Records;

/**
 * Druh záznamu, jehož události se v logu nezapisují na ID záznamu, ale na ID jiného agregátu (dohoda: čtený záznam je její
 * verze, události `RuleAgreed` a `RuleEnded` patří dohodě samé). Paměť nástrojů (#2137) pozná změnu záznamu podle událostí
 * jeho agregátu, a tak druh říká, který to je; druh bez značky zapisuje události na ID svého záznamu.
 */
interface WritesOnOtherAggregate
{
    /** Adresa agregátu, na který se zapisují události záznamu `$address`; adresa záznamu sama, když agregát nenajde. */
    public function aggregateOf(RecordAddress $address): RecordAddress;
}
