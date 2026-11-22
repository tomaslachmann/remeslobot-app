<?php

use App\Domain\Actions\InvocationHistory;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Výrazový index pro čtení historie příkazů nad zakázkou ({@see InvocationHistory}, #1217):
 * povedené příkazy typu podle `jobId` ze vstupu. `lower` je v indexu, protože `jobId` pochází od modelu a čte se
 * malými písmeny. Podmínka `outcome = 'ok'` odpovídá `Outcome::Ok` a dotaz ji musí mít stejnou. Bez indexu by každá složka čekala na sekvenční průchod záznamy příkazů firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("create index action_invocations_job_history on action_invocations (company_id, command_type, (lower(input->>'jobId'))) where outcome = 'ok'");
    }

    public function down(): void
    {
        DB::statement('drop index if exists action_invocations_job_history');
    }
};
