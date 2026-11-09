<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ověřené místo realizace (#865, rozhodnutí v #818): zakázka si k textu adresy od zákazníka trvale
 * drží jen `place_id` poskytovatele geocodingu. Souřadnice ani text adresy od poskytovatele se
 * neukládají (podmínky Google, rozbor v #816); poloha se čte přes `Geocoding::location()`.
 *
 * `job_site_offered_place_ids` jsou `place_id` nabídnutá k adrese, která je u zakázky zatím
 * neověřená (zakladatel 9. 11. 2026: „Pamatovat nabídnuté“): ověřit jde jen jedním z nich. Sloupec
 * a ne tabulka, protože nabídka patří k jediné adrese zakázky a s ověřením mizí; RLS i firmu má
 * řádek zakázky.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('jobs', function (Blueprint $table) {
            $table->text('job_site_place_id')->nullable();
            $table->jsonb('job_site_offered_place_ids')->nullable();
        });
        // Ověření bez adresy nedává smysl; ověřené místo už nabídku nedrží.
        DB::statement("alter table jobs add constraint jobs_job_site_place_check check (job_site_place_id is null or (btrim(job_site_place_id) <> '' and job_site_address is not null and job_site_offered_place_ids is null))");
        DB::statement("alter table jobs add constraint jobs_job_site_offered_places_check check (job_site_offered_place_ids is null or (jsonb_typeof(job_site_offered_place_ids) = 'array' and job_site_address is not null))");
    }

    public function down(): void
    {
        DB::statement('alter table jobs drop constraint jobs_job_site_offered_places_check');
        DB::statement('alter table jobs drop constraint jobs_job_site_place_check');
        Schema::table('jobs', function (Blueprint $table) {
            $table->dropColumn(['job_site_place_id', 'job_site_offered_place_ids']);
        });
    }
};
