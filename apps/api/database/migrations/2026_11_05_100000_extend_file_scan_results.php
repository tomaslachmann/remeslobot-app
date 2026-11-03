<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Antivirová kontrola (#160): verdikt „nejde ověřit“ (ClamAV obsah nedokázal prohlédnout celý)
 * a název nalezené signatury pro upozornění řemeslníka.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table file_objects drop constraint file_objects_scan_status_check');
        DB::statement('alter table file_objects alter column scan_status type varchar(16)');
        DB::statement("alter table file_objects add constraint file_objects_scan_status_check check (scan_status in ('pending', 'clean', 'infected', 'unverifiable'))");
        DB::statement('alter table file_objects add column scan_signature varchar(255)');
    }

    public function down(): void
    {
        DB::statement('alter table file_objects drop column scan_signature');
        DB::statement('alter table file_objects drop constraint file_objects_scan_status_check');
        // Neověřitelný obsah zůstane skrytý jako zavirovaný.
        DB::statement("update file_objects set scan_status = 'infected' where scan_status = 'unverifiable'");
        DB::statement('alter table file_objects alter column scan_status type varchar(8)');
        DB::statement("alter table file_objects add constraint file_objects_scan_status_check check (scan_status in ('pending', 'clean', 'infected'))");
    }
};
