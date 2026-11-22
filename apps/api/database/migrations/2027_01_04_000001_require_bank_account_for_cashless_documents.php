<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Bezhotovostní doklad nese bankovní účet (#271, rozhodnutí zakladatele 22. 11. 2026): bez účtu ho nejde zaplatit
 * ani dát QR platbu. Účet je ve snímku dodavatele (`supplier_snapshot.bank_account`), stejně jako ho tam dává
 * `PaymentTerms`, a CHECK chce to, z čeho vzniká QR platba: neprázdný IBAN jako řetězec. Hotovostní doklad účet mít
 * může i nemusí. U konceptu je způsob platby NULL a CHECK projde; u bezhotovostního dokladu chybějící klíč odmítne
 * `coalesce` (bez něj by NULL prošel).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table documents add constraint documents_cashless_bank_account_check check (
                payment_method <> 'cashless' or coalesce(
                    jsonb_typeof(supplier_snapshot #> '{bank_account,iban}') = 'string' and supplier_snapshot #>> '{bank_account,iban}' <> '',
                    false
                )
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('alter table documents drop constraint documents_cashless_bank_account_check');
    }
};
