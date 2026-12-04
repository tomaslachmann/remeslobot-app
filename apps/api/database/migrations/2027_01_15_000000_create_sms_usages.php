<?php

use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Měření odchozích SMS na firmu (#1035): počet částí a cena z doručenky poskytovatele. Jen sleduje, nic
 * neomezuje ani neúčtuje (rozhodnutí zakladatele 12. 11. 2026). Řádek je jeden pokus o odeslání, klíč je
 * reference pokusu (`{message_id}:{attempt}`), takže opakovaná doručenka nic nepřičte dvakrát.
 * Bez čísla, textu a odkazu na člověka: technický log bez osobních údajů, retenci ani výmazu člověka
 * nepodléhá a zaniká s firmou (ADR 0040).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sms_usages', function (Blueprint $table) {
            $table->foreignUuid('company_id')->constrained('companies')->cascadeOnDelete();
            $table->string('reference', 80);
            // Den firmy (v jejím pásmu), určí se při prvním zápisu; podle něj se skládá měsíc.
            $table->date('local_date');
            // Počet částí SMS: z doručenky ('provider'), nebo spočítaný z kódování a délky textu ('computed').
            $table->unsignedSmallInteger('parts')->nullable();
            $table->string('parts_source', 16)->nullable();
            // Cena z doručenky v miliontinách měny (0,0589 EUR = 58900); měna ISO 4217.
            $table->unsignedBigInteger('price_micro')->nullable();
            $table->char('currency', 3)->nullable();
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['company_id', 'reference']);
            $table->index(['local_date']);
        });
        DB::statement("alter table sms_usages add constraint sms_usages_parts_check check (parts is null and parts_source is null or parts > 0 and parts_source in ('provider', 'computed'))");
        DB::statement('alter table sms_usages add constraint sms_usages_price_check check ((price_micro is null) = (currency is null))');
        // Technický log mimo Actions::run (ADR 0035): aplikace jen doplňuje části a cenu z doručenky.
        CompanyTable::enableUpdatableLogRls('sms_usages', ['parts', 'parts_source', 'price_micro', 'currency']);
        // Řádek osobní údaje nenese a retenční role ho mazat nesmí (jako `company_spend_days`).
        DB::statement('revoke delete on sms_usages from '.Roles::RETENTION);
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_usages');
    }
};
