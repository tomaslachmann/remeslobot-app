<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

/**
 * Oblast, kterou Bára označuje vlastní text zákazníkovi (`topic` ve `write_customer`, #260). Popis čte model, který text
 * píše, i kontrola, která označení ověřuje ({@see TemplateAreas::topics()}). Podle označení platí pro vlastní text i dohoda
 * oblasti, nejen dohoda o zprávách.
 */
interface DescribesTopic extends TemplateArea
{
    /** Čeho se zpráva týká, ve 2. pádě („termínů“). */
    public function topicAbout(): string;
}
