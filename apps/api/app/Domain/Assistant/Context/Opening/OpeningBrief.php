<?php

namespace App\Domain\Assistant\Context\Opening;

/**
 * Věta pro model, že jeho zprávu zákazníkovi začne představení (oznámení AI, ADR 0033), které přidá kód (#720,
 * zakladatel: „Model ví a nezdraví“). Jedna věta pro každý tah, jehož text jde zákazníkovi: odpověď v rozhovoru
 * (`CustomerContext`) i vlastní zprávu Hlídače (`WatcherOpening`, #2033). Bez představení věta není a model
 * pozdraví sám, když se to hodí: jiný pozdrav kód před jeho text nelepí. Text modelu kód nečte ani nemění (ADR 0041).
 */
final readonly class OpeningBrief
{
    private const string TEXT = 'Před tvoji odpověď se v této zprávě sama přidá věta „%s“. Pozdrav i představení tedy zákazník dostane v ní, ty se v textu nezdrav, nepředstavuj a jdi rovnou k věci.';

    /** Věta pro představení `$disclosure`; bez představení `null`. */
    public static function of(?string $disclosure): ?string
    {
        return $disclosure === null ? null : sprintf(self::TEXT, $disclosure);
    }
}
