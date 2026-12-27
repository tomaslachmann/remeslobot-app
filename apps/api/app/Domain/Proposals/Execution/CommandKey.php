<?php

namespace App\Domain\Proposals\Execution;

/**
 * Klíč příkazu, který exekutor provede za rozhodnutou kartu ({@see ProposalExecutor}): `proposal:{id}:command`, další kroky
 * `proposal:{id}:command:{n}`. Podle klíče jde poznat, ze které karty událost příkazu vznikla ({@see self::cardId()}).
 */
final class CommandKey
{
    private const string COMMAND = 'command';

    /** Krok `$step` příkazu karty (u příkazu bez kroků jediný, 0). */
    public static function of(string $cardId, int $step): string
    {
        return "proposal:{$cardId}:".self::COMMAND.($step === 0 ? '' : ":{$step}");
    }

    /** Karta, jejíž příkaz klíč nese; `null`, když je klíč odjinud. */
    public static function cardId(string $key): ?string
    {
        $parts = explode(':', $key);

        return $parts[0] === 'proposal' && ($parts[2] ?? null) === self::COMMAND ? $parts[1] : null;
    }
}
