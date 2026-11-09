<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Výchozí místo člena firmy (#819): adresa, jak ji řekl, a poloha. Polohu drží buď trvalý odkaz
 * `place_id` (souřadnice z Google smí zůstat nejvýš 30 dní, rozbor v #816, proto se čtou přes
 * geocoding), nebo vlastní souřadnice, které z Google nejsou (ukázková data). Obojí naráz ne.
 * Členství kvůli změně výchozího místa dostává verzi (ADR 0038); posouvá ji jen `SetHomeBase`,
 * přijetí pozvání ani jiná změna členství ne.
 *
 * TODO(#296): adresa bydliště je osobní údaj člena; výmaz ji musí smazat i ze vstupu `SetHomeBase` (ADR 0040).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->unsignedInteger('version')->default(1);
            $table->text('home_base_address')->nullable();
            // Google neuvádí nejvyšší délku place_id; strop 512 znaků drží CHECK.
            $table->text('home_base_place_id')->nullable();
            $table->double('home_base_latitude')->nullable();
            $table->double('home_base_longitude')->nullable();
        });
        DB::statement(<<<'SQL'
            alter table memberships add constraint memberships_home_base_check check (
                (home_base_address is null or (btrim(home_base_address) <> '' and char_length(home_base_address) <= 500))
                and (home_base_latitude is null) = (home_base_longitude is null)
                and (home_base_latitude is null or (home_base_latitude between -90 and 90 and home_base_longitude between -180 and 180))
                and (home_base_place_id is null or (btrim(home_base_place_id) <> '' and char_length(home_base_place_id) <= 512 and home_base_latitude is null))
                and (home_base_address is not null or (home_base_place_id is null and home_base_latitude is null))
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('alter table memberships drop constraint memberships_home_base_check');
        Schema::table('memberships', fn (Blueprint $table) => $table->dropColumn([
            'version', 'home_base_address', 'home_base_place_id', 'home_base_latitude', 'home_base_longitude',
        ]));
    }
};
