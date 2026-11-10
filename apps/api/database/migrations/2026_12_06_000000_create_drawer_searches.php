<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Hledání v šuplíku (#896): otázka řemeslníka z lišty v Šuplíku, přihrádka, odkud ji položil
 * (`null` = celý šuplík), a co mu na ni Bára odpověděla. Odpověď zůstává u hledání, do rozhovoru
 * nejde (zakladatel 4. 11. 2026). Patří firmě (RLS, složený cizí klíč na členství, ADR 0038)
 * a jen tomu, kdo se ptal (`CompanyTable::ownedByUser`): odpověď může nést i to, co si Bára
 * pamatuje jen o něm (zakladatel 10. 11. 2026: „Ano, jen on sám“). Zapisuje se jen akcí
 * v `Actions::run`. `turn_id` je jen stopa bez cizího klíče: tahy jsou technický log s vlastní
 * retencí. Tah nad hledáním běží v režimu `drawer_search`.
 */
return new class extends Migration
{
    private const string MODES = "'tradesman', 'customer', 'phone', 'watcher', 'dictation'";

    public function up(): void
    {
        Schema::create('drawer_searches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->uuid('user_id');
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])->on('memberships')->restrictOnDelete();
            $table->text('question');
            $table->string('section', 32)->nullable();
            $table->uuid('turn_id')->nullable();
            $table->string('state', 16)->default('searching');
            // Kde Bára zrovna hledá: věta, kterou napsala před nástrojem.
            $table->text('status_text')->nullable();
            $table->jsonb('answer')->nullable();
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->timestampsTz(6);
            $table->index(['company_id', 'user_id', 'created_at']);
        });
        DB::statement("alter table drawer_searches add constraint drawer_searches_state_check check (state in ('searching', 'done', 'failed', 'cancelled'))");
        CompanyTable::enableRls('drawer_searches');
        CompanyTable::ownedByUser('drawer_searches');

        $this->allowModes(self::MODES.", 'drawer_search'");
    }

    public function down(): void
    {
        // Tahy hledání by starý CHECK nepustil: zmizí s tabulkou hledání. Log tahů má RLS vynucenou
        // i pro vlastníka schématu, proto se na chvíli uvolní; kroky tahů smaže cizí klíč.
        DB::statement('alter table assistant_turns no force row level security');
        DB::statement("delete from assistant_turns where mode = 'drawer_search'");
        DB::statement('alter table assistant_turns force row level security');
        $this->allowModes(self::MODES);
        Schema::dropIfExists('drawer_searches');
    }

    private function allowModes(string $modes): void
    {
        DB::statement('alter table assistant_turns drop constraint assistant_turns_mode_check');
        DB::statement("alter table assistant_turns add constraint assistant_turns_mode_check check (mode in ({$modes}))");
    }
};
