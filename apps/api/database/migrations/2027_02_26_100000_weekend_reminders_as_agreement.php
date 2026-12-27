<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Odpověď „smí připomínky i o zakázaném víkendu?“ je dohoda `weekend_reminders` (#1619), vynucená kódem jako ostatní druhy
 * v `EXCLUDE`. V `outbound_settings` nic dalšího nebylo, tabulka proto zaniká. Odpovědi se nepřenášejí (před pilotem nejsou
 * firmy a tabulka neví, kdo odpověděl): kdo odpověděl dřív, toho se Bára při dalším zdržení zeptá znovu a do té doby nic nepošle.
 */
return new class extends Migration
{
    /** Druhy vynucené kódem před touto migrací; moduly s `enforced()` hlídá `RulesSchemaTest`. */
    private const string BEFORE = "'never_initiate', 'autonomy', 'initiation_window', 'briefing_time', 'customer_replies'";

    public function up(): void
    {
        $this->enforce(self::BEFORE.", 'weekend_reminders'");
        Schema::drop('outbound_settings');
    }

    /** Tabulka jako před migrací, prázdná. */
    public function down(): void
    {
        Schema::create('outbound_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->unique('company_id');
            $table->boolean('weekend_reminders')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
        });
        CompanyTable::enableRls('outbound_settings');
        $this->enforce(self::BEFORE);
    }

    private function enforce(string $kinds): void
    {
        DB::statement('alter table rule_versions drop constraint rule_versions_enforced_overlap');
        DB::statement("alter table rule_versions add constraint rule_versions_enforced_overlap exclude using gist (company_id with =, kind with =, scope_type with =, scope_id with =, rule_version_topic(params) with =, valid_during with &&) where (kind in ({$kinds}))");
    }
};
