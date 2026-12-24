<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Výmaz člověka smaže jeho nepřijaté nabídky celé, i s odeslanými verzemi (#1569, rozhodnutí zakladatele 23. 12. 2026).
 * Odeslanou verzi a její položky proto jde smazat, jen když nabídka na zákazníka nečeká a on ji nepřijal. Verze čekající
 * a přijaté nabídky zůstávají zamčené a změnit nejde žádnou odeslanou (ADR 0006).
 */
return new class extends Migration
{
    /** Je nabídka verze `%s` uzavřená bez přijetí? */
    private const string CLOSED = <<<'SQL'
        if TG_OP = 'DELETE' and exists (select 1 from quotes
            where company_id = OLD.company_id and id = %s and state not in ('sent', 'accepted')) then
            return OLD;
        end if;
        SQL;

    public function up(): void
    {
        self::protectRevisions(sprintf(self::CLOSED, 'OLD.quote_id'));
        self::protectLines(sprintf(self::CLOSED, '(select quote_id from quote_revisions where company_id = OLD.company_id and id = OLD.revision_id)'));
    }

    public function down(): void
    {
        self::protectRevisions('');
        self::protectLines('');
    }

    /**
     * Funkce triggeru `quote_revision_immutable` s danou výjimkou z neměnnosti odeslané verze.
     *
     * @param  literal-string  $exception
     */
    private static function protectRevisions(string $exception): void
    {
        DB::unprepared(<<<SQL
            create or replace function protect_quote_revision() returns trigger language plpgsql as \$\$
            begin
                if TG_OP = 'INSERT' then
                    if NEW.sent_at is not null then
                        raise exception 'quote_revision_must_start_as_draft' using errcode = '23514';
                    end if;
                    return NEW;
                end if;
                if OLD.sent_at is not null then
                    {$exception}
                    raise exception 'sent_quote_revision_is_immutable' using errcode = '23514';
                end if;
                if TG_OP = 'DELETE' then
                    return OLD;
                end if;
                if (NEW.id, NEW.company_id, NEW.quote_id, NEW.revision_no)
                    is distinct from (OLD.id, OLD.company_id, OLD.quote_id, OLD.revision_no) then
                    raise exception 'quote_revision_identity_is_immutable' using errcode = '23514';
                end if;
                if NEW.sent_at is not null and not exists (
                    select 1 from quote_lines where company_id = NEW.company_id and revision_id = NEW.id
                ) then
                    raise exception 'quote_lines_required' using errcode = '23514';
                end if;
                return NEW;
            end
            \$\$;
            SQL);
    }

    /**
     * Funkce triggeru `quote_line_immutable` s danou výjimkou z neměnnosti položek odeslané verze.
     *
     * @param  literal-string  $exception
     */
    private static function protectLines(string $exception): void
    {
        DB::unprepared(<<<SQL
            create or replace function protect_quote_line() returns trigger language plpgsql as \$\$
            declare
                parent_id uuid;
                owner_id uuid;
                sent timestamptz;
            begin
                if TG_OP = 'UPDATE' and (NEW.id, NEW.company_id, NEW.revision_id)
                    is distinct from (OLD.id, OLD.company_id, OLD.revision_id) then
                    raise exception 'quote_line_identity_is_immutable' using errcode = '23514';
                end if;
                if TG_OP = 'DELETE' then
                    parent_id := OLD.revision_id;
                    owner_id := OLD.company_id;
                else
                    parent_id := NEW.revision_id;
                    owner_id := NEW.company_id;
                end if;
                -- Sdílí zámek s odesláním: souběžný zápis položky nemůže projít po zafixování.
                select sent_at into sent from quote_revisions
                    where company_id = owner_id and id = parent_id for update;
                if not found then
                    raise exception 'quote_revision_not_found' using errcode = '23503';
                end if;
                if sent is not null then
                    {$exception}
                    raise exception 'sent_quote_lines_are_immutable' using errcode = '23514';
                end if;
                if TG_OP = 'DELETE' then
                    return OLD;
                end if;
                return NEW;
            end
            \$\$;
            SQL);
    }
};
