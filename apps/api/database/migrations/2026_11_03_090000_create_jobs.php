<?php

use App\Domain\Jobs\CloseReason;
use App\Domain\Jobs\JobStatus;
use App\Domain\Jobs\JobStatusPolicy;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zakázky a jejich kontaktní osoby (CONTEXT: Zakázka, Stav zakázky, Kontaktní osoba;
 * datový model §4). Zakázka je kořen agregátu: stav a kontaktní osoby k ní patří a mění
 * se jen akcemi modulu. Kapitola místnosti (`room_messages.job_id`) přidává navazující
 * migrace; místnost se k zakázce neváže sloupcem, protože je unikátní na člověka.
 *
 * Výčty stavu a důvodu uzavření mají CHECK jako ostatní výčty jádra, ale seznam se bere
 * z kódu (`JobStatus`, `CloseReason`, `JobStatusPolicy`), aby měl jeden zdroj pravdy.
 * Seznam `CloseReason` je otevřená otázka zakladatele: jeho změna znamená novou migraci
 * CHECKu, sestavenou stejnou cestou.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'customer_person_id', 'persons');
            $table->string('title');
            // Zatím text; strukturovanou adresu a polohu přidá #143.
            $table->text('job_site_address')->nullable();
            $table->string('status', 16);
            $table->boolean('status_overridden')->default(false);
            $table->string('close_reason', 32)->nullable();
            // Volná poznámka k důvodu; do události nepatří (ADR 0040).
            $table->text('close_note')->nullable();
            $table->string('source_channel', 16);
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
            $table->index(['company_id', 'status']);
        });
        $statuses = self::sqlList(JobStatus::cases());
        $closing = self::sqlList(array_filter(JobStatus::cases(), app(JobStatusPolicy::class)->requiresCloseReason(...)));
        $reasons = self::sqlList(CloseReason::cases());
        DB::statement("alter table jobs add constraint jobs_status_check check (status in ({$statuses}))");
        // Zdroj je jméno z `JobSources` (kanál z registru Rooms.Channels, nebo ruční založení); ověřuje akce.
        // CHECK by opisoval registry a nový kanál by vyžadoval migraci, proto tu není.
        DB::statement("alter table jobs add constraint jobs_close_reason_check check (close_reason is null or close_reason in ({$reasons}))");
        // Ztracená a zrušená zakázka má důvod, otevřená ani dokončená ne. Poznámka patří
        // jen k uzavřené zakázce.
        DB::statement("alter table jobs add constraint jobs_close_reason_required_check check ((status in ({$closing})) = (close_reason is not null))");
        DB::statement("alter table jobs add constraint jobs_close_note_check check (close_note is null or status in ({$closing}))");
        DB::statement("alter table jobs add constraint jobs_title_check check (btrim(title) <> '')");
        DB::statement('alter table jobs add constraint jobs_version_check check (version >= 1)');
        CompanyTable::enableRls('jobs');

        Schema::create('job_contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            // Unikát (company_id, job_id, person_id) pokrývá i dotaz podle zakázky.
            CompanyTable::foreign($table, 'job_id', 'jobs', index: false);
            CompanyTable::foreign($table, 'person_id', 'persons');
            $table->text('note')->nullable();
            $table->timestampsTz();
            $table->unique(['company_id', 'job_id', 'person_id']);
        });
        CompanyTable::enableRls('job_contacts');
    }

    /**
     * Hodnoty výčtu jako seznam pro SQL `in (…)`. Hodnoty jsou z kódu, ne ze vstupu.
     *
     * @param  array<BackedEnum>  $cases
     */
    private static function sqlList(array $cases): string
    {
        return implode(', ', array_map(fn (BackedEnum $case) => "'{$case->value}'", $cases));
    }

    public function down(): void
    {
        Schema::dropIfExists('job_contacts');
        Schema::dropIfExists('jobs');
    }
};
