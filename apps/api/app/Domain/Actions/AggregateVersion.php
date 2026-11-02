<?php

namespace App\Domain\Actions;

use Illuminate\Database\Eloquent\Model;

/**
 * Optimistické zamykání agregátu přes sloupec `version` (ADR 0038).
 */
final class AggregateVersion
{
    /**
     * Posune verzi agregátu, jen když odpovídá očekávané. Jinak vyhodí konflikt
     * a nic nezapíše.
     */
    public static function advance(Model $aggregate, int $expected): void
    {
        $updated = $aggregate->newQuery()
            ->whereKey($aggregate->getKey())
            ->where('version', $expected)
            ->update(['version' => $expected + 1]);

        if ($updated !== 1) {
            throw self::conflict($aggregate, $expected);
        }

        $aggregate->setAttribute('version', $expected + 1);
        $aggregate->syncOriginalAttribute('version');
    }

    /**
     * Ověří očekávanou verzi agregátu načteného pod zámkem řádku ještě před pravidly akce:
     * zastaralý příkaz je konflikt (ADR 0038), i kdyby ho pravidla jinak odmítla.
     */
    public static function expect(Model $aggregate, int $expected): void
    {
        if ($aggregate->getAttribute('version') !== $expected) {
            throw self::conflict($aggregate, $expected);
        }
    }

    private static function conflict(Model $aggregate, int $expected): ConflictException
    {
        $key = $aggregate->getKey();

        return new ConflictException(sprintf('%s %s má jinou verzi než %d.', $aggregate::class, is_scalar($key) ? (string) $key : '?', $expected));
    }
}
