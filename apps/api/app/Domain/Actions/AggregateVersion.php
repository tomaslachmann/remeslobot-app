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
            $key = $aggregate->getKey();

            throw new ConflictException(sprintf('%s %s má jinou verzi než %d.', $aggregate::class, is_scalar($key) ? (string) $key : '?', $expected));
        }

        $aggregate->setAttribute('version', $expected + 1);
        $aggregate->syncOriginalAttribute('version');
    }
}
