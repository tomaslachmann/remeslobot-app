<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pojistka tvaru návrhů z #29 (N4 review #157): obsah otázky má diskriminátor `kind` a příkaz
 * `customer_reply` pole `reply_to_input_id`. Dnes takové návrhy nikde uložené nejsou, takže
 * datová migrace není potřeba; kdyby se #29 nasazoval nad daty se starým tvarem, migrace
 * selže místo toho, aby je nové jádro tiše odmítalo. Nic nemění, `down()` nic nedělá.
 */
return new class extends Migration
{
    public function up(): void
    {
        $questions = DB::table('proposals')->where('type', 'question')->whereRaw("payload->>'kind' is null")->count();
        $replies = DB::table('proposals')
            ->whereRaw("payload->'command'->>'type' = 'customer_reply'")
            ->whereRaw("payload->'command'->'input'->'reply_to_input_id' is null")
            ->count();

        if ($questions > 0 || $replies > 0) {
            throw new RuntimeException("Návrhy ve starém tvaru (#29): {$questions} otázek bez kind, {$replies} odpovědí zákazníkovi bez reply_to_input_id. Převeď je dřív, než migrace projde.");
        }
    }

    public function down(): void {}
};
