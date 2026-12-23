<?php

namespace App\Domain\Rooms\HeldMessages;

use Closure;
use PDOException;
use RuntimeException;

/**
 * Práci se zadrženou zprávou (#238) přerušila chyba databáze. Nese jen SQLSTATE, nikdy původní výjimku ani její text:
 * `QueryException` má v hlášení SQL i s hodnotami, tedy číslo a text soukromé zprávy, a hlášení jde do logu.
 */
final class HeldMessageFailed extends RuntimeException
{
    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     *
     * @param-immediately-invoked-callable $work
     *
     * @throws self
     */
    public static function guard(Closure $work): mixed
    {
        try {
            return $work();
        } catch (PDOException $e) {
            throw new self("Zadrženou zprávu se nepodařilo zpracovat, chyba databáze {$e->getCode()}.");
        }
    }
}
