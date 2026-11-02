<?php

namespace App\Domain\Events\Schema;

use App\Domain\Events\EventType;
use Illuminate\Support\Str;

/**
 * Pole, která v payloadu události nesmí být (ADR 0040): jména, kontakty, adresy, volný text
 * a identifikátory lidí. Porovnává slova ve jméně pole (`customer_phone` → `customer`, `phone`),
 * ne obsah. Odkaz na záznam (`Field::id()`, třeba `message_id`) nese jen UUID, proto se nekontroluje.
 */
final class ForbiddenFields
{
    public const array WORDS = [
        // jména
        'name', 'firstname', 'lastname', 'surname', 'fullname', 'nickname',
        // kontakty a adresy
        'phone', 'email', 'mail', 'address', 'street', 'city', 'zip', 'postcode', 'ip', 'location', 'latitude', 'longitude',
        // volný text
        'text', 'body', 'message', 'note', 'notes', 'comment', 'content', 'description', 'title', 'subject', 'summary', 'transcript',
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
            if (! $field->reference && array_intersect(explode('_', Str::snake($name)), self::WORDS) !== []) {
                $violations[] = $name;
            }
        }

        return $violations;
    }
}
