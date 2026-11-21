<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\SharedTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Šablony dohod oboru (#262, ADR 0044; datový model §6): výchozí dohody, se kterými nový řemeslník nezačíná
 * prázdný. Jsou to sdílená data pro všechny firmy, bez RLS, aplikace je smí jen číst. Po potvrzení se z nich stanou
 * dohody firmy s původem `template` a odkazem na řádek šablony (`origin_ref`). Katalog pravidel z ADR 0032
 * (`catalog_version`, `definition`) nevzniká: šablona je druh dohody, rozsah, parametry a kanonická věta.
 *
 * Obor podlahář (`flooring`) má čtyři volné dohody z vize 4.1, slovy ticketu #262; u zakázky bez pohybu a poptávky
 * bez rozhodnutí Bára upozorní řemeslníka, zákazníkovi nic (zakladatel 21. 11. 2026). Servis, sezóna a recenze v ní
 * nejsou. Nový obor nebo změnu věty přidá nová migrace; ID řádků se nemění, odkazují na ně potvrzené dohody.
 *
 * Výchozí samostatnost oblastí šablona nenese: první den se Bára ve všech třech oblastech ptá a bez ptaní pošle jen
 * šablony, které nic nového neslibují (rozhodnutí zakladatele 5. 11. 2026 v #58), a to je stav bez povolení.
 * TODO(#58): povolení oblastí (`autonomy_settings`) zatím nevznikají.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rule_templates', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Obor (klíč šablony); obor firmy šabloně přiřadí seznámení (#305).
            $table->string('trade', 32);
            $table->string('kind', 32);
            // Rozsah dohody; šablona oboru platí pro celou firmu (`company`), takže ID rozsahu nenese.
            $table->string('scope_type', 32);
            // Parametry druhu (objekt); tvar ověří modul druhu při potvrzení.
            $table->jsonb('params');
            $table->text('canonical_sentence');
            // Pořadí, v jakém je seznámení ukáže.
            $table->smallInteger('position');
            $table->unique(['trade', 'position']);
        });
        DB::statement("alter table rule_templates add constraint rule_templates_trade_check check (trade ~ '".Named::PATTERN."')");
        DB::statement("alter table rule_templates add constraint rule_templates_kind_check check (kind ~ '".Named::PATTERN."')");
        DB::statement("alter table rule_templates add constraint rule_templates_scope_type_check check (scope_type ~ '".Named::PATTERN."')");
        DB::statement("alter table rule_templates add constraint rule_templates_params_check check (jsonb_typeof(params) = 'object')");
        DB::statement("alter table rule_templates add constraint rule_templates_sentence_check check (btrim(canonical_sentence) <> '')");

        DB::table('rule_templates')->insert([
            ['id' => '55e5d35e-7d59-4399-ac20-7d5b7f92fe35', 'trade' => 'flooring', 'kind' => 'free', 'scope_type' => 'company', 'params' => '{}', 'canonical_sentence' => 'Nabídky urguj po 3 dnech.', 'position' => 1],
            ['id' => 'e62df2e3-d860-47d7-bd77-3a9764b33c3d', 'trade' => 'flooring', 'kind' => 'free', 'scope_type' => 'company', 'params' => '{}', 'canonical_sentence' => 'Faktury připomínej 3 dny po splatnosti.', 'position' => 2],
            ['id' => '68ea77af-e335-43ad-8d88-351c351ffda4', 'trade' => 'flooring', 'kind' => 'free', 'scope_type' => 'company', 'params' => '{}', 'canonical_sentence' => 'Zakázka bez pohybu 10 dní: upozorni mě.', 'position' => 3],
            ['id' => '14db1c68-29e8-45e0-9836-3e81aa250527', 'trade' => 'flooring', 'kind' => 'free', 'scope_type' => 'company', 'params' => '{}', 'canonical_sentence' => 'Poptávka bez rozhodnutí 24 h: upozorni mě.', 'position' => 4],
        ]);

        SharedTable::readOnlyForApp('rule_templates');
    }

    public function down(): void
    {
        Schema::dropIfExists('rule_templates');
    }
};
