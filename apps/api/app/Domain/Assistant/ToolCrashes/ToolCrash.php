<?php

namespace App\Domain\Assistant\ToolCrashes;

use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Ai\ModelFailed;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnAbandoned;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\LostConnectionException;
use PDOException;
use Throwable;
use UnexpectedValueException;

/**
 * Výjimka, kterou při volání nástroje vyhodilo rozhodnutí brány ({@see ToolCalls}, #1713). Tah stavíme podle Claude Code
 * (#68): neočekávaná chyba nástroje se nahlásí (`report()`) a model ji dostane jako výsledek s chybou, z obecné věty
 * bez textu výjimky. Bára pak řekne, že se to nepovedlo, nebo zkusí jinou cestu; tah nespadne.
 *
 * Výjimku infrastruktury, kterou spraví opakování tahu jobem, tahle třída nezachytí, propadne dál jako dřív
 * ({@see self::RETRIED}): databáze (`PDOException` s `QueryException` a uváznutím, i fronta a zámky, které v databázi
 * leží), ztracené spojení, čekání na zámek, port modelu ({@see ModelFailed}) i volání modelu stranou, které neodpovědělo
 * podle schématu (`UnexpectedValueException` z {@see ClaimCheck}: selhání kontroly je zavřené, tah spadne a job ho
 * zopakuje), klíč příkazu, který se právě provádí ({@see IdempotencyKeyConflict}), a tah, který mezitím převzal jiný
 * požadavek ({@see TurnAbandoned}). Rozhoduje typ výjimky i kterékoli výjimky, kterou nese jako předchozí, nikdy její text.
 *
 * Rozdělaný zápis nástroje se vrátí sám: zápisy nástrojů jdou v transakcích (`Actions::run`, `CompanyContext::run`)
 * a výjimka je opustí rollbackem dřív, než ji tahle třída dostane.
 */
final class ToolCrash
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string TEXT = 'Nástroj nečekaně selhal na chybě na naší straně, ne kvůli tvému vstupu. Zkus to jinou cestou, nebo řekni, že se to teď nepovedlo.';

    /** @var list<class-string<Throwable>> */
    public const array RETRIED = [
        PDOException::class,
        LostConnectionException::class,
        LockTimeoutException::class,
        ModelFailed::class,
        UnexpectedValueException::class,
        IdempotencyKeyConflict::class,
        TurnAbandoned::class,
    ];

    /**
     * Výsledek pro model za výjimku `$e` nástroje; výjimku infrastruktury ({@see self::RETRIED}) vyhodí znovu, tah
     * pak zopakuje job.
     */
    public static function outcome(Throwable $e): ToolOutcome
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            foreach (self::RETRIED as $retried) {
                if ($cause instanceof $retried) {
                    throw $e;
                }
            }
        }
        report($e);

        return ToolOutcome::error(self::TEXT);
    }
}
