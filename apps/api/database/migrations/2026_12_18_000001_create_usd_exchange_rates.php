<?php

use App\Support\Tenancy\SharedTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Denní kurz USD z kurzovního lístku ČNB (#1117, rozhodnutí zakladatele 16. 11. 2026: „Denní kurz
 * ČNB“): převádí útratu firmy za model (mikro-USD) na koruny pro stropy útraty. Sdílená data bez
 * firmy a bez RLS. Řádek je kurz s datem platnosti z lístku; plánovaná úloha ho jednou denně
 * připíše a aplikace ho už nemění ani nemaže.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('usd_exchange_rates', function (Blueprint $table) {
            // Den, pro který ČNB kurz vyhlásila (`validFor`); víkend a svátek řádek nemají.
            $table->date('valid_on')->primary();
            // Kolik USD kurz převádí (na lístku dnes 1).
            $table->integer('amount');
            // Kolik tisícin koruny stojí `amount` USD: lístek má kurz na tři desetinná místa.
            $table->bigInteger('rate_millicrowns');
            $table->timestampTz('fetched_at')->useCurrent();
        });
        DB::statement('alter table usd_exchange_rates add constraint usd_exchange_rates_amount_check check (amount > 0)');
        DB::statement('alter table usd_exchange_rates add constraint usd_exchange_rates_rate_check check (rate_millicrowns > 0)');

        SharedTable::appendOnlyForApp('usd_exchange_rates');
    }

    public function down(): void
    {
        Schema::dropIfExists('usd_exchange_rates');
    }
};
