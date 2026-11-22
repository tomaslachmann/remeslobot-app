<?php

use App\Domain\Appointments\Booking\OfferedTimes;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Časy, které Bára zákazníkovi nabídla (#714): komu, kdy, kterého člena a jaký druh termínu.
 * Řádek vzniká, až když odpověď přijaly odchozí zprávy; platí jen, dokud zpráva zákazníkovi opravdu
 * odešla (`message_id`, stav čte {@see OfferedTimes}). `hold_deadline` je lhůta vypočtená při zápisu.
 *
 * TODO(#296): retence a výmaz člověka: řádky odkazují na člověka a zprávu přes `restrictOnDelete` (ADR 0040).
 * Sloučení lidí převede `person_id` na výsledný záznam (`TimeOffersMergeStep`, #1111).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('time_offers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'person_id', 'persons', index: false);
            $table->uuid('worker_user_id');
            $table->foreign(['company_id', 'worker_user_id'])->references(['company_id', 'user_id'])->on('memberships')->restrictOnDelete();
            CompanyTable::foreign($table, 'message_id', 'room_messages');
            $table->string('kind', 16);
            $table->timestampTz('starts_at');
            $table->timestampTz('ends_at');
            $table->timestampTz('offered_at');
            $table->timestampTz('hold_deadline');
            $table->index(['company_id', 'person_id', 'starts_at']);
        });
        DB::statement("alter table time_offers add constraint time_offers_kind_check check (kind in ('survey', 'work'))");
        DB::statement('alter table time_offers add constraint time_offers_range_check check (starts_at < ends_at)');
        CompanyTable::enableRls('time_offers');
    }

    public function down(): void
    {
        Schema::dropIfExists('time_offers');
    }
};
