<?php

namespace App\Domain\Events\Schema;

use App\Domain\Events\EventType;
use Illuminate\Support\Str;

/**
 * Pole, která v payloadu události nesmí být (ADR 0040): jména, kontakty, adresy, volný text
 * a identifikátory lidí. Porovnává slova ve jméně pole (identifikátor v kódu, ne obsah):
 * `customerPhone2`, `customer-phone` i `IBAN` najde. Odkaz na záznam (`Field::id()`, třeba
 * `message_id`) nese jen UUID, proto se nekontroluje.
 */
final class ForbiddenFields
{
    /** Slova v jednotném čísle a malými písmeny. */
    public const array WORDS = [
        // jména
        'name', 'firstname', 'lastname', 'surname', 'fullname', 'nickname', 'username',
        // kontakty a adresy
        'phone', 'email', 'mail', 'address', 'street', 'city', 'zip', 'postcode', 'ip', 'location', 'latitude', 'longitude',
        // volný text
        'text', 'body', 'message', 'note', 'comment', 'content', 'description', 'title', 'subject', 'summary', 'transcript',
        // identifikátory lidí a účtů
        'birth', 'birthdate', 'ico', 'dic', 'iban', 'account',
    ];

    /**
     * Zakázaná pole ve schématu typu; prázdný seznam je v pořádku.
     *
     * @return list<string>
     */
    public static function in(EventType $type): array
    {
        $violations = [];

        foreach ($type->payload() as $name => $field) {
            if (! $field->reference && array_intersect(self::words($name), self::WORDS) !== []) {
                $violations[] = $name;
            }
        }

        return $violations;
    }

    /**
     * Slova jména pole: dělí na nealfanumerických znacích a na hranicích velkých písmen
     * (i u zkratek: `customerIBANNumber` → customer, iban, number), bez koncových číslic,
     * malými písmeny a v jednotném čísle.
     *
     * @return list<string>
     */
    private static function words(string $name): array
    {
        $spaced = (string) preg_replace(['/(?<=[a-z0-9])(?=[A-Z])/', '/(?<=[A-Z])(?=[A-Z][a-z])/'], ' ', $name);
        $words = preg_split('/[^A-Za-z0-9]+/', $spaced, flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return array_map(fn (string $word) => Str::singular(rtrim(strtolower($word), '0123456789')), $words);
    }
}
