<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const string CURRENT = "'expired', 'unconfirmed', 'declined', 'released', 'withdrawn', 'original_cancelled', 'lost_collision', 'cancelled', 'superseded'";

    public function up(): void
    {
        // Podržení uvolněné vrácením přiřazení nezmeškal řemeslník, proto nemůže být `expired` (#692).
        $this->replaceCheck(self::CURRENT.", 'assignment_returned'");
    }

    public function down(): void
    {
        $this->replaceCheck(self::CURRENT);
    }

    private function replaceCheck(string $reasons): void
    {
        DB::statement('alter table appointments drop constraint appointments_end_reason_check');
        DB::statement("alter table appointments add constraint appointments_end_reason_check check (end_reason in ({$reasons}))");
    }
};
