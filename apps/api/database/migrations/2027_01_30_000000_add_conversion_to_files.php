<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Převod nahraného obrázku na JPEG pro PDF (#1961): převedený soubor vedle originálu (systémový soubor téhož
 * předmětu), nebo čas, kdy převod selhal. Nejvýš jedno z obojího; bez obojího převod čeká nebo se netýká.
 * Smazání převedeného souboru odkaz vynuluje, originál zůstane. Před pilotem nejsou data, nic se nepřevádí zpětně.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table files add column converted_file_id uuid, add column conversion_failed_at timestamptz');
        DB::statement('alter table files add constraint files_converted_file_foreign foreign key (company_id, converted_file_id) references files (company_id, id) on delete set null (converted_file_id)');
        DB::statement('alter table files add constraint files_conversion_check check (converted_file_id is null or conversion_failed_at is null)');
    }

    public function down(): void
    {
        DB::statement('alter table files drop column converted_file_id, drop column conversion_failed_at');
    }
};
