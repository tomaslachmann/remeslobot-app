<?php

namespace App\Domain\Ai\Internal\Recording;

use PDOException;
use RuntimeException;
use Throwable;

/**
 * Záznam volání modelu se nepodařilo uložit. Nese jen model, účel a SQLSTATE,
 * nikdy zprávu původní výjimky: ta může obsahovat celý prompt s osobními údaji.
 */
final class ModelCallNotRecorded extends RuntimeException
{
    public static function from(string $model, string $purpose, Throwable $e): self
    {
        $pdo = $e instanceof PDOException ? $e : $e->getPrevious();
        $state = $pdo instanceof PDOException ? (string) $pdo->getCode() : $e::class;

        return new self(sprintf('Volání modelu %s (%s) se nezaznamenalo: %s.', $model, mb_substr($purpose, 0, 64), $state));
    }
}
