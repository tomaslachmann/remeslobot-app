<?php

namespace App\Domain\Assistant\Tools;

use App\Domain\Jobs\Job;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;

/**
 * Zakázky, které čekají na kontrolu řemeslníka a na které Bára u zákazníka nenaváže (rozhodnutí
 * zakladatele 14. 11. 2026, #738): poptávka vznikla v tahu i nad zprávou člověka, jehož přiřazení se
 * pak vrátilo. Kontrola je oznámení řemeslníkovi s klíčem {@see self::key()}; dokud je otevřené,
 * zakázka mezi zakázkami zákazníka pro Báru není ({@see CustomerJobs}). Rozhodnutím řemeslníka
 * („beru na vědomí“) nebo stažením karty kontrola končí.
 */
final readonly class JobsUnderReview
{
    /** Klíč karty ke kontrole: jedna na zakázku, opakované vrácení druhou nezaloží. */
    public static function key(string $jobId): string
    {
        return "job.review:{$jobId}";
    }

    /**
     * Které z `$jobIds` čekají na kontrolu. Čte ve firmě z `CompanyContext::run()` volajícího (RLS).
     *
     * @param  list<string>  $jobIds
     * @return list<string>
     */
    public function among(array $jobIds): array
    {
        if ($jobIds === []) {
            return [];
        }
        $open = Proposal::query()->whereIn('idempotency_key', array_map(self::key(...), $jobIds))
            ->whereIn('status', ProposalStatus::open())->pluck('idempotency_key')->all();

        return array_values(array_filter($jobIds, fn (string $id) => in_array(self::key($id), $open, true)));
    }

    /**
     * Zakázky zákazníka `$personId` (i uzavřené), které čekají na kontrolu; bez člověka žádné. Pro
     * posluchače paměti zákazníka: paměť takové zakázky před ním nezazní. Čte ve firmě z kontextu volajícího.
     *
     * @return list<string>
     */
    public function ofPerson(?string $personId): array
    {
        if ($personId === null) {
            return [];
        }
        /** @var list<string> $jobIds */
        $jobIds = Job::query()->where('customer_person_id', $personId)->pluck('id')->all();

        return $this->among($jobIds);
    }

    /**
     * Vznikla už ke zakázce karta ke kontrole, ať čeká, nebo je rozhodnutá? Druhá by klíč zopakovala
     * s jiným obsahem, kdyby se mezitím změnil název zakázky. Čte ve firmě z kontextu volajícího.
     */
    public function raised(string $jobId): bool
    {
        return Proposal::query()->where('idempotency_key', self::key($jobId))->exists();
    }
}
