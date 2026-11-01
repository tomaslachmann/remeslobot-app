<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Státní svátky a dny pracovního klidu ČR podle zákona č. 245/2000 Sb. (ADR 0038:
 * svátky jsou data). Tabulka je jediný zdroj pravdy; data jsou v migraci zmražená,
 * další roky přidá nová migrace (připomene to test pokrytí let).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('holidays', function (Blueprint $table) {
            $table->date('date')->primary();
            $table->string('name');
        });

        DB::table('holidays')->insert(array_map(fn (array $row) => ['date' => $row[0], 'name' => $row[1]], [
            ['2026-01-01', 'Den obnovy samostatného českého státu, Nový rok'],
            ['2026-04-03', 'Velký pátek'],
            ['2026-04-06', 'Velikonoční pondělí'],
            ['2026-05-01', 'Svátek práce'],
            ['2026-05-08', 'Den vítězství'],
            ['2026-07-05', 'Den slovanských věrozvěstů Cyrila a Metoděje'],
            ['2026-07-06', 'Den upálení mistra Jana Husa'],
            ['2026-09-28', 'Den české státnosti'],
            ['2026-10-28', 'Den vzniku samostatného československého státu'],
            ['2026-11-17', 'Den boje za svobodu a demokracii a Mezinárodní den studentstva'],
            ['2026-12-24', 'Štědrý den'],
            ['2026-12-25', '1. svátek vánoční'],
            ['2026-12-26', '2. svátek vánoční'],
            ['2027-01-01', 'Den obnovy samostatného českého státu, Nový rok'],
            ['2027-03-26', 'Velký pátek'],
            ['2027-03-29', 'Velikonoční pondělí'],
            ['2027-05-01', 'Svátek práce'],
            ['2027-05-08', 'Den vítězství'],
            ['2027-07-05', 'Den slovanských věrozvěstů Cyrila a Metoděje'],
            ['2027-07-06', 'Den upálení mistra Jana Husa'],
            ['2027-09-28', 'Den české státnosti'],
            ['2027-10-28', 'Den vzniku samostatného československého státu'],
            ['2027-11-17', 'Den boje za svobodu a demokracii a Mezinárodní den studentstva'],
            ['2027-12-24', 'Štědrý den'],
            ['2027-12-25', '1. svátek vánoční'],
            ['2027-12-26', '2. svátek vánoční'],
            ['2028-01-01', 'Den obnovy samostatného českého státu, Nový rok'],
            ['2028-04-14', 'Velký pátek'],
            ['2028-04-17', 'Velikonoční pondělí'],
            ['2028-05-01', 'Svátek práce'],
            ['2028-05-08', 'Den vítězství'],
            ['2028-07-05', 'Den slovanských věrozvěstů Cyrila a Metoděje'],
            ['2028-07-06', 'Den upálení mistra Jana Husa'],
            ['2028-09-28', 'Den české státnosti'],
            ['2028-10-28', 'Den vzniku samostatného československého státu'],
            ['2028-11-17', 'Den boje za svobodu a demokracii a Mezinárodní den studentstva'],
            ['2028-12-24', 'Štědrý den'],
            ['2028-12-25', '1. svátek vánoční'],
            ['2028-12-26', '2. svátek vánoční'],
            ['2029-01-01', 'Den obnovy samostatného českého státu, Nový rok'],
            ['2029-03-30', 'Velký pátek'],
            ['2029-04-02', 'Velikonoční pondělí'],
            ['2029-05-01', 'Svátek práce'],
            ['2029-05-08', 'Den vítězství'],
            ['2029-07-05', 'Den slovanských věrozvěstů Cyrila a Metoděje'],
            ['2029-07-06', 'Den upálení mistra Jana Husa'],
            ['2029-09-28', 'Den české státnosti'],
            ['2029-10-28', 'Den vzniku samostatného československého státu'],
            ['2029-11-17', 'Den boje za svobodu a demokracii a Mezinárodní den studentstva'],
            ['2029-12-24', 'Štědrý den'],
            ['2029-12-25', '1. svátek vánoční'],
            ['2029-12-26', '2. svátek vánoční'],
            ['2030-01-01', 'Den obnovy samostatného českého státu, Nový rok'],
            ['2030-04-19', 'Velký pátek'],
            ['2030-04-22', 'Velikonoční pondělí'],
            ['2030-05-01', 'Svátek práce'],
            ['2030-05-08', 'Den vítězství'],
            ['2030-07-05', 'Den slovanských věrozvěstů Cyrila a Metoděje'],
            ['2030-07-06', 'Den upálení mistra Jana Husa'],
            ['2030-09-28', 'Den české státnosti'],
            ['2030-10-28', 'Den vzniku samostatného československého státu'],
            ['2030-11-17', 'Den boje za svobodu a demokracii a Mezinárodní den studentstva'],
            ['2030-12-24', 'Štědrý den'],
            ['2030-12-25', '1. svátek vánoční'],
            ['2030-12-26', '2. svátek vánoční'],
            ['2031-01-01', 'Den obnovy samostatného českého státu, Nový rok'],
            ['2031-04-11', 'Velký pátek'],
            ['2031-04-14', 'Velikonoční pondělí'],
            ['2031-05-01', 'Svátek práce'],
            ['2031-05-08', 'Den vítězství'],
            ['2031-07-05', 'Den slovanských věrozvěstů Cyrila a Metoděje'],
            ['2031-07-06', 'Den upálení mistra Jana Husa'],
            ['2031-09-28', 'Den české státnosti'],
            ['2031-10-28', 'Den vzniku samostatného československého státu'],
            ['2031-11-17', 'Den boje za svobodu a demokracii a Mezinárodní den studentstva'],
            ['2031-12-24', 'Štědrý den'],
            ['2031-12-25', '1. svátek vánoční'],
            ['2031-12-26', '2. svátek vánoční'],
            ['2032-01-01', 'Den obnovy samostatného českého státu, Nový rok'],
            ['2032-03-26', 'Velký pátek'],
            ['2032-03-29', 'Velikonoční pondělí'],
            ['2032-05-01', 'Svátek práce'],
            ['2032-05-08', 'Den vítězství'],
            ['2032-07-05', 'Den slovanských věrozvěstů Cyrila a Metoděje'],
            ['2032-07-06', 'Den upálení mistra Jana Husa'],
            ['2032-09-28', 'Den české státnosti'],
            ['2032-10-28', 'Den vzniku samostatného československého státu'],
            ['2032-11-17', 'Den boje za svobodu a demokracii a Mezinárodní den studentstva'],
            ['2032-12-24', 'Štědrý den'],
            ['2032-12-25', '1. svátek vánoční'],
            ['2032-12-26', '2. svátek vánoční'],
            ['2033-01-01', 'Den obnovy samostatného českého státu, Nový rok'],
            ['2033-04-15', 'Velký pátek'],
            ['2033-04-18', 'Velikonoční pondělí'],
            ['2033-05-01', 'Svátek práce'],
            ['2033-05-08', 'Den vítězství'],
            ['2033-07-05', 'Den slovanských věrozvěstů Cyrila a Metoděje'],
            ['2033-07-06', 'Den upálení mistra Jana Husa'],
            ['2033-09-28', 'Den české státnosti'],
            ['2033-10-28', 'Den vzniku samostatného československého státu'],
            ['2033-11-17', 'Den boje za svobodu a demokracii a Mezinárodní den studentstva'],
            ['2033-12-24', 'Štědrý den'],
            ['2033-12-25', '1. svátek vánoční'],
            ['2033-12-26', '2. svátek vánoční'],
            ['2034-01-01', 'Den obnovy samostatného českého státu, Nový rok'],
            ['2034-04-07', 'Velký pátek'],
            ['2034-04-10', 'Velikonoční pondělí'],
            ['2034-05-01', 'Svátek práce'],
            ['2034-05-08', 'Den vítězství'],
            ['2034-07-05', 'Den slovanských věrozvěstů Cyrila a Metoděje'],
            ['2034-07-06', 'Den upálení mistra Jana Husa'],
            ['2034-09-28', 'Den české státnosti'],
            ['2034-10-28', 'Den vzniku samostatného československého státu'],
            ['2034-11-17', 'Den boje za svobodu a demokracii a Mezinárodní den studentstva'],
            ['2034-12-24', 'Štědrý den'],
            ['2034-12-25', '1. svátek vánoční'],
            ['2034-12-26', '2. svátek vánoční'],
            ['2035-01-01', 'Den obnovy samostatného českého státu, Nový rok'],
            ['2035-03-23', 'Velký pátek'],
            ['2035-03-26', 'Velikonoční pondělí'],
            ['2035-05-01', 'Svátek práce'],
            ['2035-05-08', 'Den vítězství'],
            ['2035-07-05', 'Den slovanských věrozvěstů Cyrila a Metoděje'],
            ['2035-07-06', 'Den upálení mistra Jana Husa'],
            ['2035-09-28', 'Den české státnosti'],
            ['2035-10-28', 'Den vzniku samostatného československého státu'],
            ['2035-11-17', 'Den boje za svobodu a demokracii a Mezinárodní den studentstva'],
            ['2035-12-24', 'Štědrý den'],
            ['2035-12-25', '1. svátek vánoční'],
            ['2035-12-26', '2. svátek vánoční'],
        ]));

        // Sdílená data bez firmy: aplikace je smí jen číst. Role aplikace je ta,
        // pod kterou se připojuje výchozí spojení (ADR 0011).
        // Jméno bere i z DB_URL (getConfig vrací rozparsované). Když role neexistuje,
        // migrace selže nahlas: tichý přeskok by nechal tabulku zapisovatelnou.
        $appRole = DB::connection('pgsql')->getConfig('username');
        if (! is_string($appRole) || DB::scalar('select exists(select 1 from pg_roles where rolname = ?)', [$appRole]) !== true) {
            throw new RuntimeException('Aplikační role pro revoke na holidays neexistuje: '.var_export($appRole, true));
        }
        if ($appRole === DB::scalar('select current_user')) {
            throw new RuntimeException("Aplikace a migrace běží pod stejnou rolí {$appRole}; aplikace musí mít vlastní roli (README, Databáze a oddělení firem).");
        }
        DB::statement('revoke insert, update, delete, truncate on holidays from '.DB::getQueryGrammar()->wrap($appRole));
    }

    public function down(): void
    {
        Schema::dropIfExists('holidays');
    }
};
