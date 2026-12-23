<?php

namespace App\Domain\People\Erasure\Ledger;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\People\Actions\ErasePerson;
use App\Domain\People\Merge\PersonMerge;
use App\Domain\People\Person;
use App\Support\Tenancy\CompanyContext;
use RuntimeException;
use Throwable;

/**
 * Zopakuje výmazy po obnově databáze ze zálohy (#297, ADR 0040): lidi z kopie ledgeru ({@see ErasureLedgerCopy}), kteří
 * jsou v obnovené databázi zase celí, vymaže znovu touž akcí {@see ErasePerson}, se všemi kroky domén. Už vymazaného,
 * a člověka nebo firmu, které záloha nezná, přeskočí, takže jde pustit opakovaně.
 */
final readonly class RepeatErasures
{
    public function __construct(private Actions $actions, private ErasureLedgerCopy $copy) {}

    /**
     * Selhání u jednoho člověka se nahlásí (jen ID) a ostatní se vymažou.
     *
     * @return array{repeated: int, failed: int}
     *
     * @throws RuntimeException kopie ledgeru chybí
     */
    public function run(): array
    {
        $repeated = $failed = 0;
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
