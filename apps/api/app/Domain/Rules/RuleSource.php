<?php

namespace App\Domain\Rules;

/**
 * Odkud je dohoda, která platí ({@see RuleInEffect}): potvrzená dohoda řemeslníka, nebo výchozí
 * věta druhu, když žádná dohoda není („výchozí, bez dohody“, #259).
 */
enum RuleSource: string
{
    case Agreement = 'agreement';
    case Default = 'default';

    /** Popisek zdroje u věty v kontextu parťáka (#259: „výchozí, bez dohody“). */
    public function label(): string
    {
        return match ($this) {
            self::Agreement => 'dohoda řemeslníka',
            self::Default => 'výchozí, bez dohody',
        };
    }

    /**
     * Věta, jak ji parťák dostane: dohodu řekl řemeslník svými slovy (často v 1. osobě, „tykám“),
     * proto je citovaná; výchozí věta je pokyn parťákovi, tedy bez uvozovek (#408).
     */
    public function cite(string $sentence): string
    {
        return match ($this) {
            self::Agreement => "„{$sentence}“",
            self::Default => $sentence,
        };
    }
}
