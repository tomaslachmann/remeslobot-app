<?php

use App\Support\Tenancy\SharedTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Státní svátky a dny pracovního klidu ČR podle zákona č. 245/2000 Sb. (ADR 0038:
 * svátky jsou data). Tabulka je jediný zdroj pravdy; data jsou v migraci zmražená,
 * další roky přidá nová migrace (připomene to naplánovaný `holidays:check-coverage`).
 */
return new class extends Migration
{
    /** Svátky se stálým datem (m-d). */
    private const FIXED = [
        '01-01' => 'Den obnovy samostatného českého státu, Nový rok',
        '05-01' => 'Svátek práce',
        '05-08' => 'Den vítězství',
        '07-05' => 'Den slovanských věrozvěstů Cyrila a Metoděje',
        '07-06' => 'Den upálení mistra Jana Husa',
        '09-28' => 'Den české státnosti',
        '10-28' => 'Den vzniku samostatného československého státu',
        '11-17' => 'Den boje za svobodu a demokracii a Mezinárodní den studentstva',
        '12-24' => 'Štědrý den',
        '12-25' => '1. svátek vánoční',
        '12-26' => '2. svátek vánoční',
    ];

    /** Velký pátek a Velikonoční pondělí (m-d) po rocích. */
    private const EASTER = [
        2026 => ['04-03', '04-06'],
        2027 => ['03-26', '03-29'],
        2028 => ['04-14', '04-17'],
        2029 => ['03-30', '04-02'],
        2030 => ['04-19', '04-22'],
        2031 => ['04-11', '04-14'],
        2032 => ['03-26', '03-29'],
        2033 => ['04-15', '04-18'],
        2034 => ['04-07', '04-10'],
        2035 => ['03-23', '03-26'],
    ];

    public function up(): void
    {
        Schema::create('holidays', function (Blueprint $table) {
            $table->date('date')->primary();
            $table->string('name');
        });

        $rows = [];

        foreach (self::EASTER as $year => [$goodFriday, $easterMonday]) {
            foreach (self::FIXED as $day => $name) {
                $rows[] = ['date' => "{$year}-{$day}", 'name' => $name];
            }

            $rows[] = ['date' => "{$year}-{$goodFriday}", 'name' => 'Velký pátek'];
            $rows[] = ['date' => "{$year}-{$easterMonday}", 'name' => 'Velikonoční pondělí'];
        }

        DB::table('holidays')->insert($rows);

        SharedTable::readOnlyForApp('holidays');
    }

    public function down(): void
    {
        Schema::dropIfExists('holidays');
    }
};
