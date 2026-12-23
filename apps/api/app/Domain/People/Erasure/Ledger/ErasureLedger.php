<?php

namespace App\Domain\People\Erasure\Ledger;

use App\Domain\People\Actions\ErasePerson;
use App\Support\Tenancy\Connections;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Tabulka `erasure_ledger` (CONTEXT: Záznam o výmazu, #297, ADR 0040): kdo byl kdy vymazán, jen ID. Zapisuje ji
 * {@see ErasePerson} ve své transakci. Obnova databáze ze zálohy vrátí i ji do starého stavu, proto se průběžně kopíruje
 * mimo databázi ({@see ErasureLedgerCopy}) a výmaz se opakuje z kopie ({@see RepeatErasures}).
 */
final class ErasureLedger
{
    /**
     * Každé ID má vlastní řádek, i člověk sloučený do vymazaného: v záloze starší než sloučení je to ještě
     * samostatný člověk se jménem.
     *
     * @param  non-empty-list<string>  $personIds
     */
    public static function record(string $companyId, array $personIds, CarbonImmutable $erasedAt): void
    {
        // Řádek už může být: po obnově jen části tabulek se výmaz opakuje, ale ledger zůstal.
        DB::table('erasure_ledger')->insertOrIgnore(array_map(
            fn (string $personId) => ['company_id' => $companyId, 'person_id' => $personId, 'erased_at' => $erasedAt],
            $personIds,
        ));
    }

    /**
     * Všechny záznamy napříč firmami; RLS obchází retenční role, která tu smí jen číst.
     *
     * @return list<object{company_id: string, person_id: string, erased_at: string}>
     */
    public static function all(): array
    {
        /** @var list<object{company_id: string, person_id: string, erased_at: string}> $rows */
        $rows = DB::connection(Connections::RETENTION)->select('select company_id, person_id, erased_at from erasure_ledger order by erased_at, person_id');

        return $rows;
    }
}
