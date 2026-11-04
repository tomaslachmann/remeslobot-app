<?php

namespace App\Domain\Conversation\Blocks;

use App\Domain\Conversation\ConversationServiceProvider;
use App\Support\Registry\Named;

/**
 * Druh bloku v rozhovoru (CONTEXT: Blok): den, týden, volno, návštěvy… Modul v podsložce
 * `Blocks/<Druh>` registrovaný pod {@see ConversationServiceProvider::BLOCK_TYPES}; jméno je
 * `type` bloku a podle něj aplikace blok vykreslí. Jádro rozhovoru se podle druhu nevětví:
 * jaké sloty blok má, říká schéma modulu. Nový druh = nový modul a registrace.
 */
interface BlockType extends Named
{
    /**
     * JSON Schema slotů bloku (`{"type": "object", …}`). Zápis bloku sloty ověří proti němu;
     * sloty navíc nebo jiného tvaru jsou odmítnutí.
     */
    public function schema(): string;
}
