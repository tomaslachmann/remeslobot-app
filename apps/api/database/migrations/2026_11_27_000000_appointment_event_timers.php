<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Časovače termínu jako události (#229): naplánovaný `remind_customer` se jmenuje `hold_expiring`
 * a domluvený termín, který ještě neskončil, dostane `end_appointment` (10 minut po konci poslední
 * části). Termíny, které už skončily, ho nedostanou: jinak by se po nasazení naráz zapsaly
 * události i podněty za staré návštěvy. Obojí je moje rozhodnutí (implementace).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("update appointments set timer = 'hold_expiring' where timer = 'remind_customer'");
        DB::statement(<<<'SQL'
            update appointments a
            set timer = 'end_appointment', timer_at = ends.at + interval '10 minutes'
            from (
                select appointment_id, max(upper(during)) as at
                from appointment_days
                group by appointment_id
            ) ends
            where ends.appointment_id = a.id
              and a.state = 'agreed'
              and a.timer is null
              and ends.at + interval '10 minutes' > now()
            SQL);
    }

    public function down(): void
    {
        DB::statement("update appointments set timer = null, timer_at = null where timer = 'end_appointment'");
        DB::statement("update appointments set timer = 'remind_customer' where timer = 'hold_expiring'");
    }
};
