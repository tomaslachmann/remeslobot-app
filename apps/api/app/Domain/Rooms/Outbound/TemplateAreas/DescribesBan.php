<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas;

use App\Domain\Rules\Kinds\MessageAreas;

/**
 * Oblast, jejíž zákaz zpráv i jeho zrušení mají vlastní větu ({@see MessageAreas::banSentence()}), protože složená z toho, o čem její zprávy
 * jsou ({@see TemplateArea::about()}), nedává na kartě smysl: „Sama nezahajuj zprávy o ostatním.“ (#2537).
 */
interface DescribesBan
{
    /** Celá věta zákazu, aby parťák v oblasti sám zahajoval zprávy, i s tečkou. */
    public function banSentence(): string;

    /** Celá věta, která takový zákaz ruší, i s tečkou. */
    public function liftedBanSentence(): string;
}
