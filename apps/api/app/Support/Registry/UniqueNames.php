<?php

namespace App\Support\Registry;

use Closure;
use LogicException;

/**
 * Kontrola jedinečnosti jmen při sestavení registru: dvě varianty se stejným jménem jsou
 * chyba. Nový registr variant dědí {@see NamedRegistry}, který ji používá; přímo ji volají
 * jen starší registry (typy událostí `EventTypes`, konzumenti `EventConsumers`, ovladače modelu
 * `Drivers`, druhy identifikátorů `IdentifierTypes`, kanály `Channels`, filtry odesílatelů
 * `SenderScreens`), dokud nepřejdou na `NamedRegistry`.
 */
final class UniqueNames
{
    /**
     * @template T
     *
     * @param  iterable<T>  $items
     * @param  Closure(T): string  $name
     * @param  string  $kind  co se registruje, do chybové zprávy („Typ události“)
     * @return array<string, T> podle jména
     */
    public static function index(iterable $items, Closure $name, string $kind): array
    {
        $indexed = [];

        foreach ($items as $item) {
            $key = $name($item);

            if (isset($indexed[$key])) {
                throw new LogicException(sprintf('%s %s je registrovaný dvakrát (%s, %s).', $kind, $key, get_debug_type($indexed[$key]), get_debug_type($item)));
            }

            $indexed[$key] = $item;
        }

        return $indexed;
    }
}
