<?php

namespace App\Domain\Proposals\Types\Approval;

use App\Domain\Actions\Rejection;
use App\Domain\Proposals\Commands\ComposesFacts;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\DeferredCommand;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Text karty schválení u příkazu, který ho skládá ze vstupu ({@see ComposesText}; review PR #520):
 * chybějící text se doplní ze vstupu a jiný než složený se odmítne. Karta tak nemůže říkat jinou
 * částku nebo věc, než jaká se po souhlasu provede. Ostatní příkazy text nechávají na volajícím.
 */
final readonly class ComposedText
{
    /**
     * Obsah s textem ze vstupu, když chybí a příkaz ho skládá; jinak beze změny.
     *
     * @param  array<string, mixed>  $payload
     * @param  CommandCall  $call  příkaz z obsahu
     * @return array<string, mixed>
     */
    public static function complete(array $payload, CommandCall $call, DeferredCommands $commands): array
    {
        if (array_key_exists('text', $payload)) {
            return $payload;
        }
        $handler = $commands->find($call->name);
        $text = self::composes($handler) ? $handler->text($call->input) : null;

        return $text === null ? $payload : ['text' => $text, ...$payload];
    }

    /**
     * Skládá příkaz text karty ze vstupu? Jediné místo tohoto pravidla.
     *
     * @phpstan-assert-if-true ComposesText $command
     */
    public static function composes(?DeferredCommand $command): bool
    {
        return $command instanceof ComposesText;
    }

    /**
     * Fakta, ze kterých příkaz karty s obsahem `$payload` text složil ({@see ComposesFacts}, #1717 B1'): `null`, když text
     * nesložil příkaz z dat (píše ho Bára, nebo obsah nemá čitelný příkaz); prázdné, když příkaz text skládá, ale fakta
     * nevydá. Jediné místo, kde znění karty platí jako složené z dat.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>|null
     */
    public static function factsOf(array $payload, DeferredCommands $commands): ?array
    {
        $call = self::callOf($payload);
        $command = $call === null ? null : $commands->find($call->name);
        if ($call === null || ! self::composes($command)) {
            return null;
        }

        return $command instanceof ComposesFacts ? $command->composedFacts($call->input) : [];
    }

    /**
     * Složil znění karty s obsahem `$payload` příkaz z dat? Levná otázka bez faktů ({@see self::factsOf()} u nabídky
     * sahá do databáze), pravidlo je {@see self::composes()}.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function composedFromData(array $payload, DeferredCommands $commands): bool
    {
        $call = self::callOf($payload);

        return $call !== null && self::composes($commands->find($call->name));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function callOf(array $payload): ?CommandCall
    {
        try {
            return ApprovalCall::of($payload);
        } catch (Rejection) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection `invalid_payload`, když text neodpovídá vstupu
     */
    public static function check(?string $text, DeferredCommand $command, array $input): void
    {
        if (self::differs($text, $command, $input)) {
            throw new Rejection('invalid_payload', 'Text karty se u tohoto příkazu skládá ze vstupu; vynech ho, nebo pošli přesně ten.');
        }
    }

    /**
     * Říká text karty něco jiného, než co příkaz ze vstupu složí teď? Třeba po změně základu cen (#526).
     *
     * @param  array<string, mixed>  $input
     */
    public static function differs(?string $text, DeferredCommand $command, array $input): bool
    {
        return self::composes($command) && $text !== null && $text !== $command->text($input);
    }
}
