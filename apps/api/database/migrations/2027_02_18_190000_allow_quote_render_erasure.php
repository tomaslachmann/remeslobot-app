<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Výmaz člověka smaže PDF jeho odeslaných nabídek, PDF přijaté verze zůstane jako doklad o dohodě (#1569, rozhodnutí
 * zakladatele 23. 12. 2026). Záznam renderu proto jde smazat, jen když zákazník jeho verzi nepřijal; změnit nejde dál.
 */
return new class extends Migration
{
    public function up(): void
    {
        self::protect(<<<'SQL'
            if TG_OP = 'DELETE' and not exists (select 1 from quotes
                where company_id = OLD.company_id and accepted_revision_id = OLD.revision_id) then
                return OLD;
            end if;
            SQL);
    }

    public function down(): void
    {
        self::protect('');
    }

    /**
     * Funkce triggeru `quote_render_immutable` s danou výjimkou z neměnnosti.
     *
     * @param  literal-string  $exception
     */
    private static function protect(string $exception): void
    {
        DB::unprepared(<<<SQL
            create or replace function protect_quote_render() returns trigger language plpgsql as \$\$
            begin
                if TG_OP = 'INSERT' then
                    if not exists (select 1 from quote_revisions
                        where company_id = NEW.company_id and id = NEW.revision_id and sent_at is not null) then
                        raise exception 'quote_render_needs_sent_revision' using errcode = '23514';
                    end if;
                    return NEW;
                end if;
                {$exception}
                raise exception 'quote_render_is_immutable' using errcode = '23514';
            end
            \$\$;
            SQL);
    }
};
