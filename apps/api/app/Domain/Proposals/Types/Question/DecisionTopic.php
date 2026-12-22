<?php

namespace App\Domain\Proposals\Types\Question;

use App\Domain\Proposals\CustomerPaymentQuestions;

/**
 * Téma rozhodnutí (CONTEXT: Téma rozhodnutí; #1181, návrh #1196): o čem řemeslník kartou rozhoduje. Jeden výčet
 * sdílí předání z tvrzení `handoff` (`topic_kind`, #629) i otázka z `ask_tradesman` a `ask_for_decision`. Téma
 * určuje model, kód jen hlídá, že k jednomu tématu čeká nejvýš jedna karta; z textu ho kód neodvozuje (ADR 0041).
 *
 * `other` je „cokoli jiného“, ne jedno rozhodnutí: různé jiné věci jsou různé karty (#399), proto klíč nemá.
 *
 * Výčet je uzavřený a nemá růst v seznam druhů rozhodnutí (`price`, `address`…): Bára je asistent, ne formulář
 * (#1196). Téma je jen malý klíč proti zdvojeným kartám, ne registr polí ani databáze možností.
 */
final class DecisionTopic
{
    /** Pole tématu v obsahu otázky i ve vstupu nástroje. */
    public const string FIELD = 'topic_kind';

    public const string DISCOUNT = 'discount';

    public const string COMPLAINT = 'complaint';

    public const string WORK_DATE = 'work_date';

    /** Zákazník se ozval k úhradě nezaplacené faktury: zaplatil, zaplatí později, pošle část (#1522). */
    public const string PAYMENT = CustomerPaymentQuestions::TOPIC;

    public const string OTHER = 'other';

    /** Témata, kde je každé jedno rozhodnutí: k jednomu čeká nejvýš jedna karta. */
    public const array KEYED = [self::DISCOUNT, self::COMPLAINT, self::WORK_DATE, self::PAYMENT];

    public const array TOPICS = [self::DISCOUNT, self::COMPLAINT, self::WORK_DATE, self::PAYMENT, self::OTHER];

    /**
     * Téma z pole obsahu, nebo `null`, když ho obsah nenese, nebo je to `other`.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function of(array $payload): ?string
    {
        $topic = $payload[self::FIELD] ?? null;

        return is_string($topic) && in_array($topic, self::KEYED, true) ? $topic : null;
    }
}
