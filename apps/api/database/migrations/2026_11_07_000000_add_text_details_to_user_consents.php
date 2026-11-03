<?php

use App\Domain\Users\LegalDocuments\LegalText;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Přijetí souhlasu s otiskem a jazykem znění a s verzí a otiskem textů obrazovky registrace
 * (#177; zakladatel v #163: „Verze, hash, jazyk, čas“, u #176 Z3: texty registrace verzovat).
 *
 * Moje rozhodnutí (implementace): sloupce smí být prázdné jen u souhlasů zapsaných před #177;
 * takové jsou zatím jen ve vývoji (u verze `2026-11` zakladatel u #176, Z6: „Ne, jen vývoj“).
 * Nové řádky hlídá kontrola `not valid`: platí pro každý nový a změněný řádek, staré se
 * nepřepočítávají a otisk se jim nedomýšlí.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('alter table user_consents add column content_hash char(64), add column language varchar(2),'
            .' add column registration_texts_version varchar(32), add column registration_texts_hash char(64)');

        $version = "'^".LegalText::VERSION_PATTERN."$'";
        $hash = "'^".LegalText::HASH_PATTERN."$'";
        DB::statement('alter table user_consents add constraint user_consents_text_check check ('
            ."version ~ {$version} and content_hash is not null and content_hash ~ {$hash}"
            ." and language is not null and language ~ '^[a-z]{2}$'"
            ." and registration_texts_version is not null and registration_texts_version ~ {$version}"
            ." and registration_texts_hash is not null and registration_texts_hash ~ {$hash}) not valid");
    }

    public function down(): void
    {
        DB::statement('alter table user_consents drop constraint user_consents_text_check');
        DB::statement('alter table user_consents drop column content_hash, drop column language,'
            .' drop column registration_texts_version, drop column registration_texts_hash');
    }
};
