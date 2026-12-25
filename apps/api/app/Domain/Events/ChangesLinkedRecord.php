<?php

namespace App\Domain\Events;

/**
 * Typ události, který mění i stav jiného záznamu, než na jehož ID se zapisuje (#1717): platba a její storno mění, kolik
 * zbývá na dokladu, dobropis opravovanou fakturu, oprava paměti paměť, kterou nahradila, koncept dokladu to, co o něm
 * nese čtení zakázky. Typ říká, která pole payloadu ID takového záznamu nesou; snímek navázaného záznamu v paměti
 * nástrojů se touhle událostí zastará stejně jako událostí vlastního agregátu (`SnapshotVersions`). Značku nese sám
 * typ, jádro paměti se podle druhu události, záznamu ani nástroje nevětví. Bez značky se navázaný záznam nehlídá,
 * proto o každém poli s ID u typu bez značky rozhoduje řádek v `tests/Arch/EventRecordEffectsTest.php` (#2384).
 */
interface ChangesLinkedRecord
{
    /**
     * Pole payloadu (typu ID, smí být `null`), která nesou ID záznamů, jejichž stav událost mění.
     *
     * @return non-empty-list<string>
     */
    public function linkedRecords(): array;
}
