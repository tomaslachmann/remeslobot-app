<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Potvrzené oslovení člověka (#56): celé oslovení v 5. pádě, jak ho řekl nebo potvrdil řemeslník („pane Nováku“,
 * „paní Horáková“). Kód ho z jména neodvozuje (ADR 0041); dokud chybí, pozdrav zprávy je jen „Dobrý den“. Je to osobní
 * údaj, takže ho drží i CHECK výmazu (#296).
 */
return new class extends Migration
{
    /** Sloupce s osobními údaji, které výmaz vyprázdní; `vocative` přibývá k seznamu z migrace `erased_at`. */
    private const array PERSONAL = [
        'display_name', 'short_name', 'initial', 'name_forms', 'unverified_contacts', 'billing_name', 'billing_street',
        'billing_building_number', 'billing_city', 'billing_postal_code', 'billing_country', 'ico', 'dic',
    ];

    public function up(): void
    {
        Schema::table('persons', fn (Blueprint $table) => $table->string('vocative', 40)->nullable());
        $this->check([...self::PERSONAL, 'vocative']);
    }

    public function down(): void
    {
        $this->check(self::PERSONAL);
        Schema::table('persons', fn (Blueprint $table) => $table->dropColumn('vocative'));
    }

    /** @param list<string> $columns */
    private function check(array $columns): void
    {
        DB::statement('alter table persons drop constraint persons_erased_empty_check');
        DB::statement('alter table persons add constraint persons_erased_empty_check check (erased_at is null or num_nonnulls('.implode(', ', $columns).') = 0)');
    }
};
