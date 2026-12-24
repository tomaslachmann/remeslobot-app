<?php

namespace App\Domain\Proposals\Types;

/**
 * Karta, jejíž znění pro řemeslníka nese upozornění, které zákazník nesmí znát (#143: na svůj čas nestihne cestu).
 * Proto není v {@see RelayedAnswerType::plainQuestion()}: to čte i kontrola zprávy zákazníkovi a složka Hlídače.
 * Bere ho jen oznámení řemeslníkovi. Schopnost má druh návrhu, který ji předá obsahu karty, i obsah sám.
 */
interface WarnsTradesman
{
    /**
     * Otázka pro řemeslníka i s upozorněním; `null`, když karta nemá na co upozornit.
     *
     * @param  array<string, mixed>  $payload  uložený obsah
     */
    public function warnedQuestion(array $payload): ?string;
}
