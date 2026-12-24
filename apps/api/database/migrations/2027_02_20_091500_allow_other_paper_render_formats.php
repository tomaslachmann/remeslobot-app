<?php

use App\Support\Registry\Named;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Vykreslení verze dokumentu i do Wordu (#2287). Které formáty jsou, ví registr `PaperFormats`; databáze hlídá jen tvar
 * jména, takže další formát se jménem do 20 znaků (délka sloupce) migraci nepotřebuje. Neměnnost a mazání s verzí se nemění.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("alter table paper_renders drop constraint paper_renders_format_check, add constraint paper_renders_format_check check (format ~ '".Named::PATTERN."')");
    }

    public function down(): void
    {
        DB::statement("alter table paper_renders drop constraint paper_renders_format_check, add constraint paper_renders_format_check check (format in ('pdf')) not valid");
    }
};
