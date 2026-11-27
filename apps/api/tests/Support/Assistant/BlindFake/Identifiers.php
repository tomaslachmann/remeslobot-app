<?php

namespace Tests\Support\Assistant\BlindFake;

use App\Domain\Ai\ToolCall;

/**
 * Strukturované identifikátory ve vstupu volání nástroje: UUID (i uvnitř adresy `people/…`) a dlouhý
 * neprůhledný řetězec (kurzor, `window_id`, `place_id`). Nečte jazyk, jen tvar řetězce.
 *
 * Záměrně se nehlídají číselná a krátká id, id v klíčích pole, id rozdělená do polí a jiné id než UUID uvnitř
 * delšího textu. Naopak dlouhý řetězec bez mezer (cesta k souboru, IBAN, slug s rokem) se bere za id; takový,
 * který model oprávněně zná, test oznámí `BlindFake::knows($id, 'důvod')`.
 */
final class Identifiers
{
    private const string UUID = '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i';

    /** Od téhle délky bez mezer a s číslicí nebo smíšenou velikostí písmen je řetězec neprůhledný. */
    private const int OPAQUE_LENGTH = 20;

    /**
     * Identifikátory ve vstupu volání, každý jednou.
     *
     * @return list<string>
     */
    public static function in(ToolCall $call): array
    {
        $found = [];
        self::collect($call->input, $found);

        return array_values(array_unique($found));
    }

    /**
     * @param  list<string>  $found
     */
    private static function collect(mixed $value, array &$found): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::collect($item, $found);
            }

            return;
        }

        if (! is_string($value)) {
            return;
        }

        if (preg_match_all(self::UUID, $value, $uuids) > 0) {
            array_push($found, ...$uuids[0]);

            return;
        }

        if (self::isOpaque($value)) {
            $found[] = $value;
        }
    }

    private static function isOpaque(string $value): bool
    {
        return strlen($value) >= self::OPAQUE_LENGTH
            && preg_match('~^[A-Za-z0-9_\-+/=.]+$~', $value) === 1
            && (preg_match('/\d/', $value) === 1 || (preg_match('/[a-z]/', $value) === 1 && preg_match('/[A-Z]/', $value) === 1));
    }
}
