<?php

namespace App\Domain\Documents\Internal;

use App\Domain\Documents\Issuance\Issuance;
use App\Domain\Documents\Types\DocumentType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use stdClass;

/**
 * Číselná řada (CONTEXT: Číselná řada; ADR 0003 a 0039): jedna na firmu, typ dokladu a rok. Číslo se
 * bere pod `FOR UPDATE` na řádku řady v transakci vystavení, takže souběžná vystavení jdou za sebou
 * a každé dostane další číslo. Vrácená transakce vrátí i posun řady: číslo nepropadne a v řadě
 * nevznikne díra. Proto žádná sekvence databáze, ta by při rollbacku číslo ztratila.
 *
 * Formát čísla na dokladu, který si firma nastaví, tu není: řada dává jen pořadí v roce.
 *
 * Vnitřek modulu: číslo bere jen vystavení ({@see Issuance}), které k němu v téže transakci zapíše doklad.
 * Posun řady bez dokladu databáze při commitu odmítne (`number_series_moved_without_document`).
 */
final class NumberSeries
{
    /**
     * Další číslo řady typu `$type` a roku `$year` ve firmě z kontextu. Řada vznikne prvním vystavením
     * v roce; souběžné založení stejné řady počká na první a pokračuje jejím dalším číslem.
     *
     * Rok je rok dne vystavení v časovém pásmu firmy (`companies.timezone`, u pilotních firem
     * Europe/Prague), ne v UTC: doklad vystavený 1. 1. v 00:30 pražského času patří do řady nového roku.
     * Rok určuje volající z okamžiku vystavení a databáze ho s `issued_at` dokladu porovná.
     *
     * @return array{series_id: string, number: int}
     */
    public static function take(DocumentType $type, int $year): array
    {
        // Mimo transakci by zámek řady skončil hned po dotazu a nic by neřadil.
        if (DB::transactionLevel() === 0) {
            throw new LogicException('Číslo z řady jde vzít jen v transakci vystavení.');
        }
        $company = CompanyContext::active();
        DB::table('number_series')->insertOrIgnore([
            'id' => (string) Str::uuid7(),
            'company_id' => $company,
            'doc_type' => $type->name(),
            'year' => $year,
            'next_no' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $series = DB::table('number_series')
            ->where('company_id', $company)
            ->where('doc_type', $type->name())
            ->where('year', $year)
            ->lockForUpdate()
            ->first(['id', 'next_no']);
        if (! $series instanceof stdClass || ! is_string($series->id) || ! is_int($series->next_no)) {
            throw new LogicException("Řada {$type->name()} {$year} po založení chybí.");
        }
        $id = $series->id;
        $number = $series->next_no;
        DB::table('number_series')->where('company_id', $company)->where('id', $id)->update(['next_no' => $number + 1, 'updated_at' => now()]);

        return ['series_id' => $id, 'number' => $number];
    }
}
