<?php

use App\Domain\Users\LegalDocuments\LegalText;
use App\Support\Registry\Named;
use App\Support\Tenancy\UserTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Zobrazení dokumentu k přečtení u uživatele (#178), například informace o zpracování údajů:
 * jedno znění (jméno dokumentu, verze, otisk a jazyk) s časem, kdy ho obrazovka registrace
 * nabídla odkazem, a zvlášť kdy si ho uživatel otevřel (zakladatel u #178: „Nabídnutou verzi
 * i otevření (Doporučeno)“). Patří k uživateli (RLS jako ostatní uživatelská data z #13),
 * mezi souhlasy (`user_consents`) ne.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_document_views', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->restrictOnDelete();
            $table->string('kind', 32);
            $table->string('version', 32);
            $table->char('content_hash', 64);
            $table->string('language', 2);
            // Znění, které uživatel otevřel, nemusí být to, které obrazovka naposledy nabídla
            // (nové vydání mezi otevřením a registrací), proto oba časy smí chybět, ne však oba.
            $table->timestampTz('offered_at')->nullable();
            $table->timestampTz('opened_at')->nullable();
            $table->timestampsTz();
            $table->unique(['user_id', 'kind', 'version', 'language']);
        });

        // Jméno dokumentu z registru (App\Domain\Users\LegalDocuments), stejný tvar jako Named::PATTERN.
        $kind = "'".Named::PATTERN."'";
        $version = "'^".LegalText::VERSION_PATTERN."$'";
        $hash = "'^".LegalText::HASH_PATTERN."$'";
        DB::statement('alter table user_document_views add constraint user_document_views_text_check check ('
            ."kind ~ {$kind} and version ~ {$version} and content_hash ~ {$hash} and language ~ '^[a-z]{2}$'"
            .' and (offered_at is not null or opened_at is not null))');
        UserTable::enableRls('user_document_views');
    }

    public function down(): void
    {
        Schema::dropIfExists('user_document_views');
    }
};
