<?php

use App\Domain\Company\Persona\Pairs\AssistantPair;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rod jména parťáka firmy (#1649): zapisuje je výběr jedné ze čtyř dvojic jméno a hlas
 * ({@see AssistantPair}). Výchozí je žena, jak odpovídá výchozímu
 * jménu „Bára“, takže se pro nikoho nic nemění, dokud řemeslník nevybere. Pády jména se neukládají,
 * jsou data výčtu ({@see AssistantPair::forms()}); `assistant_voice` je klíč dvojice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            $table->string('assistant_gender', 16)->default('female');
        });
        DB::statement("alter table companies add constraint companies_assistant_gender_check check (assistant_gender in ('female', 'male'))");
    }

    public function down(): void
    {
        DB::statement('alter table companies drop constraint companies_assistant_gender_check');
        Schema::table('companies', fn (Blueprint $table) => $table->dropColumn('assistant_gender'));
    }
};
