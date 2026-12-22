<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dohody (CONTEXT: Dohoda, v kódu pravidlo; ADR 0044, z ADR 0032 rozsah, neměnné verze s původem
 * a `EXCLUDE`; datový model §6, §9.6; #259). `rules` je identita dohody (kořen agregátu),
 * `rule_versions` její neměnné verze: druh, parametry, rozsah, kanonická věta, původ, potvrzení
 * a platnost. Nahrazení starou verzi ukončí (`valid_during`), nesmaže; jinou změnu verze odmítne
 * trigger.
 *
 * Druh (`kind`) a typ rozsahu (`scope_type`) jsou moduly v registrech modulu `Rules`, CHECK hlídá
 * jen tvar jména. Původ a stav dohody jsou jádro a mají CHECK se zmrazeným seznamem (soulad
 * s kódem hlídá `RulesSchemaTest`).
 *
 * `EXCLUDE` platí jen pro čtyři druhy vynucené kódem (ADR 0044, #260): dvě jejich verze téhož
 * druhu na stejném rozsahu se nepřekrývají platností (datový model §10 bod 6). Volné věty a tón
 * se můžou překrývat; co si odporuje, posoudí model (#261).
 */
return new class extends Migration
{
    /** Druhy vynucené kódem (ADR 0044); moduly s `enforced()` hlídá `RulesSchemaTest`. */
    private const string ENFORCED = "('never_initiate', 'autonomy', 'initiation_window', 'briefing_time')";

    public function up(): void
    {
        // Rovnost `uuid` a textu v GiST indexu EXCLUDE (založila už migrace termínů).
        DB::statement('create extension if not exists btree_gist');

        Schema::create('rules', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('state', 16);
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
        });
        DB::statement("alter table rules add constraint rules_state_check check (state in ('active', 'ended', 'disabled_auto'))");
        DB::statement('alter table rules add constraint rules_version_check check (version >= 1)');
        CompanyTable::enableRls('rules');

        Schema::create('rule_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'rule_id', 'rules');
            $table->string('kind', 32);
            // Parametry druhu (objekt); tvar ověří modul druhu.
            $table->jsonb('params');
            $table->string('scope_type', 32);
            // ID člověka, zakázky nebo firmy, jméno role nebo skupiny; ověří modul rozsahu.
            // Cizí klíč tu není; dohody člověka smaže při jeho výmazu `PersonScopeErasureStep` (#296).
            $table->string('scope_id', 64);
            $table->text('canonical_sentence');
            $table->string('origin', 16);
            // Odkud verze přišla (zpráva, návrh, šablona); polymorfní, bez cizího klíče.
            $table->uuid('origin_ref')->nullable();
            // Kdo verzi potvrdil; bez cizího klíče na `users`, ať výmaz účtu nic neblokuje.
            $table->uuid('confirmed_by');
            $table->timestampTz('confirmed_at', 6);
            $table->uuid('supersedes_id')->nullable();
            $table->timestampsTz();
            // Verzi nahradí nejvýš jedna nová verze.
            $table->unique(['company_id', 'supersedes_id']);
        });
        Schema::table('rule_versions', function (Blueprint $table) {
            $table->foreign(['company_id', 'supersedes_id'])->references(['company_id', 'id'])->on('rule_versions')->restrictOnDelete();
        });
        DB::statement('alter table rule_versions add column valid_during tstzrange not null');
        DB::statement('alter table rule_versions add constraint rule_versions_valid_during_check check (not isempty(valid_during) and lower_inc(valid_during) and not upper_inc(valid_during) and not lower_inf(valid_during))');
        DB::statement("alter table rule_versions add constraint rule_versions_kind_check check (kind ~ '".Named::PATTERN."')");
        DB::statement("alter table rule_versions add constraint rule_versions_scope_type_check check (scope_type ~ '".Named::PATTERN."')");
        DB::statement("alter table rule_versions add constraint rule_versions_origin_check check (origin in ('sentence', 'onboarding', 'template', 'proposal'))");
        DB::statement("alter table rule_versions add constraint rule_versions_params_check check (jsonb_typeof(params) = 'object')");
        DB::statement("alter table rule_versions add constraint rule_versions_sentence_check check (btrim(canonical_sentence) <> '')");
        DB::statement('create index rule_versions_kind_valid on rule_versions using gist (company_id, kind, valid_during)');
        DB::statement('alter table rule_versions add constraint rule_versions_enforced_overlap exclude using gist (company_id with =, kind with =, scope_type with =, scope_id with =, valid_during with &&) where (kind in '.self::ENFORCED.')');
        CompanyTable::enableRls('rule_versions');

        $this->immutability();
    }

    /**
     * Verze je neměnná: změnit jde jen otevřenou platnost na ukončenou se stejným začátkem
     * (nahrazení). Chyba má kód `check_violation`.
     */
    private function immutability(): void
    {
        DB::statement(<<<'SQL'
            create or replace function rule_versions_immutable() returns trigger language plpgsql as $$
            begin
                if (to_jsonb(new) - 'valid_during' - 'updated_at') is distinct from (to_jsonb(old) - 'valid_during' - 'updated_at')
                    or not upper_inf(old.valid_during)
                    or upper_inf(new.valid_during)
                    or lower(new.valid_during) is distinct from lower(old.valid_during) then
                    raise exception 'rule_versions_immutable' using errcode = 'check_violation',
                        detail = 'Verze dohody je neměnná; nahrazení jen ukončí její platnost.';
                end if;
                return new;
            end
            $$
            SQL);
        DB::statement('create trigger rule_versions_immutable before update on rule_versions for each row execute function rule_versions_immutable()');
    }

    public function down(): void
    {
        Schema::dropIfExists('rule_versions');
        Schema::dropIfExists('rules');
        DB::statement('drop function if exists rule_versions_immutable()');
    }
};
