<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pojistka proti opakování návrhu (#226): ve firmě nejvýš jeden čekající návrh (`pending`, `cancel_offered`)
 * s týmž klíčem skupiny (`group_key`). Klíč vyplní místo, které návrh zakládá (otázka řemeslníkovi:
 * subjekt, druh a přesný text); návrh bez klíče se nehlídá. Nahrazení otázky (#397) stáhne předchůdce
 * dřív, než založí nástupce, takže nástupce se stejným klíčem index nezastaví.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("create unique index proposals_pending_group_key_unique on proposals (company_id, group_key) where group_key is not null and status in ('pending', 'cancel_offered')");
    }

    public function down(): void
    {
        DB::statement('drop index proposals_pending_group_key_unique');
    }
};
