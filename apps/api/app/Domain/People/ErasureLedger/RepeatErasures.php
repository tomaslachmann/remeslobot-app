<?php

namespace App\Domain\People\ErasureLedger;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Domain\Users\Erasure\AccountErasure;
use App\Support\Tenancy\CompanyContext;
use RuntimeException;
use Throwable;

/**
 * Zopakuje výmazy po obnově databáze ze zálohy (#297, ADR 0040): lidi z kopie ledgeru ({@see ErasureLedgerCopy}), kteří
 * jsou v obnovené databázi zase celí, vymaže znovu touž akcí {@see ErasePerson}, se všemi kroky domén. Už vymazaného,
 * a člověka nebo firmu, které záloha nezná, přeskočí, takže jde pustit opakovaně. Účty, které záloha vrátila, vymaže
 * napřed ({@see AccountErasure::repeat()}, #1627): s firmou zmizí i její lidé.
 */
final readonly class RepeatErasures
{
    public function __construct(private Actions $actions, private ErasureLedgerCopy $copy, private AccountErasure $accounts) {}

    /**
     * ID lidí, kteří podle kopie ledgeru mají být vymazaní, ale databáze je má zase celé: obnovila se ze zálohy
     * a výmazy ještě nikdo nezopakoval. Jen čte.
     *
     * @return list<string>
     */
    public function waiting(): array
    {
        $waiting = [];
        foreach ($this->copy->entries() as ['companyId' => $companyId, 'personId' => $personId]) {
            $waiting[] = CompanyContext::run($companyId, fn (): ?string => self::unerased($personId));
        }

        return array_values(array_unique(array_filter($waiting)));
    }

    /**
     * Totéž pro vymazané účty (#1627).
     *
     * @return list<string>
     */
    public function waitingAccounts(): array
    {
        return AccountErasure::present($this->copy->accounts());
    }

    /**
     * Selhání u jednoho člověka nebo účtu se nahlásí (jen ID) a ostatní se vymažou. Chybějící kopie ledgeru skončí výjimkou.
     *
     * @return array{repeated: int, failed: int}
     */
    public function run(): array
    {
        $this->accounts->afterRestore();
        $repeated = $failed = 0;
        $erasedCompanies = $this->copy->erasedCompanies();
        foreach ($this->waitingAccounts() as $userId) {
            try {
                $repeated += $this->accounts->repeat($userId, $erasedCompanies) ? 1 : 0;
            } catch (Throwable $error) {
                report($error);
                $failed++;
            }
        }
        foreach ($this->copy->entries() as ['companyId' => $companyId, 'personId' => $personId]) {
            try {
                $present = CompanyContext::run($companyId, fn (): ?string => self::unerased($personId));
                if ($present === null) {
                    continue;
                }
                $result = $this->actions->run(Actor::system($companyId), new ErasePerson($present));
                if (! $result->ok()) {
                    throw new RuntimeException("Výmaz člověka {$present} firmy {$companyId} se nepodařilo zopakovat: {$result->reason}");
                }
                $repeated++;
            } catch (Throwable $error) {
                report($error);
                $failed++;
            }
        }

        return ['repeated' => $repeated, 'failed' => $failed];
    }

    /** Člověk, který je v databázi ještě s údaji. Sloučeného už v záloze vymaže výmaz výsledného; ten je v ledgeru vždy taky. */
    private static function unerased(string $personId): ?string
    {
        $person = Person::query()->find(PersonMerge::currentId($personId));

        return $person === null || $person->erased_at !== null ? null : $person->id;
    }
}
