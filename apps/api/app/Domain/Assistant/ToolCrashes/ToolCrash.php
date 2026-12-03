<?php

namespace App\Domain\Assistant\ToolCrashes;

use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OffSchemaReply;
use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\Outgoing\OutgoingText;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\TurnAbandoned;
use App\Support\Logging\SafeLog;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\LostConnectionException;
use PDOException;
use Throwable;

/**
 * Výjimka, kterou při volání nástroje vyhodilo rozhodnutí brány ({@see ToolCalls}, #1713). Tah stavíme podle Claude Code
 * (#68): neočekávaná chyba nástroje se nahlásí ({@see SafeLog::report()}) a model ji dostane jako výsledek s chybou,
 * z obecné věty bez textu výjimky. Bára pak řekne, že se to nepovedlo, nebo zkusí jinou cestu; tah nespadne.
 *
 * Modelu se výjimka vrátí, jen když volání nic trvale neuložilo ({@see DurableWrites}), a jen v prvním provedení:
 * volání, které pod svým klíčem běželo už v dřívějším pokusu tahu (obnova: verdikt brány je z kroku), mohlo uložit
 * tehdy a idempotence teď zápis jen přehraje; jeho pád propadne jobu vždy, až do zálohy po vyčerpání pokusů.
 * Spadlé volání po uloženém zápisu (akce proběhla, pak spadlo oznámení nebo karta) propadne jobu jako dřív: obnovený
 * tah volání zopakuje se stejným klíčem a idempotence zbytek dopíše. Kdyby ho dostal model, zavolal by nástroj znovu
 * s novým klíčem a zápis by se zdvojil. Rozdělaná transakce nástroje se vrátí sama: výjimka ji opustí rollbackem dřív, než ji
 * tahle třída dostane, a takový zápis trvalý není.
 *
 * Výjimku infrastruktury, kterou spraví opakování tahu jobem, tahle třída nezachytí, propadne dál jako dřív
 * ({@see self::RETRIED}): databáze (`PDOException` s `QueryException` a uváznutím, i fronta a zámky, které v databázi
 * leží), ztracené spojení, čekání na zámek, port modelu ({@see ModelFailed}) i volání modelu stranou, které neodpovědělo
 * podle schématu ({@see OffSchemaReply}: kontrola tvrzení, výběr kandidáta; selhání je zavřené, job tah zopakuje), klíč
 * příkazu, který se právě provádí ({@see IdempotencyKeyConflict}), a tah, který mezitím převzal jiný požadavek
 * ({@see TurnAbandoned}). Rozhoduje typ výjimky i kterékoli výjimky, kterou nese jako předchozí, nikdy její text.
 *
 * Vrácená chyba je formální neúspěch ({@see AttemptFailure::Formal}): nástroje s vlastním počítadlem pokusů
 * ({@see OutgoingText}) ji započtou do malého stropu formálních chyb, takže nástroj, který padá pokaždé, tah ukončí
 * po pár kolech. Nástrojům bez počítadla druh nevadí, krok ho jen nese.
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
        OffSchemaReply::class,
        IdempotencyKeyConflict::class,
        TurnAbandoned::class,
    ];

    /**
     * Výsledek pro model za výjimku `$e` nástroje. Výjimku infrastruktury ({@see self::RETRIED}) a výjimku volání,
     * které mohlo trvale zapsat (`$mayHaveStored`: zapsalo teď, nebo pod svým klíčem běželo už v dřívějším pokusu
     * tahu), vyhodí znovu; tah pak zopakuje job.
     */
    public static function outcome(Throwable $e, bool $mayHaveStored): ToolOutcome
    {
        if ($mayHaveStored || self::retried($e)) {
            throw $e;
        }
        SafeLog::report($e);

        return ToolOutcome::error(self::TEXT)->failedAs(AttemptFailure::Formal);
    }

    private static function retried(Throwable $e): bool
    {
        for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
            foreach (self::RETRIED as $retried) {
                if ($cause instanceof $retried) {
                    return true;
                }
            }
        }

        return false;
    }
}
