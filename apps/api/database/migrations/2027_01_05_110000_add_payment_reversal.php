<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Storno platby (CONTEXT: Platba; #52 část C): platba se nemaže, označí se jako stornovaná (zakladatel 23. 11. 2026:
 * „platba se nemaže, označí se jako stornovaná a faktura se vrátí do stavu k úhradě“). Značka je kdo a kdy storno
 * potvrdil. Neměnnost platby (`payment_immutable`) pustí jen tuhle jednu změnu na dosud nestornované platbě;
 * částka, zdroj, den a původ zůstanou. Alokace stornované platby zůstanou jako stopa, ale do zaplaceného se
 * nepočítají: v triggeru alokací ani v `DocumentBilling`. Na stornovanou platbu nejde alokovat.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Kdo storno potvrdil: účet bez cizího klíče jako `told_by` a `domain_events.actor_id`, záznam o penězích
        // nesmí zablokovat výmaz uživatele.
        DB::statement('alter table payments add column reversed_at timestamptz null, add column reversed_by uuid null');
        DB::statement('alter table payments add constraint payments_reversal_check check ((reversed_at is null) = (reversed_by is null))');
        DB::unprepared(<<<'SQL'
            create or replace function protect_payment() returns trigger language plpgsql as $$
            begin
                -- Jediná povolená změna: storno dosud nestornované platby. Porovnání celého řádku bez sloupců storna
                -- drží neměnné i sloupce, které přibudou později.
                if TG_OP = 'UPDATE' and OLD.reversed_at is null and NEW.reversed_at is not null
                    and to_jsonb(NEW) - array['reversed_at', 'reversed_by', 'updated_at'] = to_jsonb(OLD) - array['reversed_at', 'reversed_by', 'updated_at'] then
                    return NEW;
                end if;
                raise exception 'payment_is_immutable' using errcode = '23514';
            end
            $$;
            SQL);
        $this->guardAllocations(reversed: true);
    }

    public function down(): void
    {
        $this->guardAllocations(reversed: false);
        DB::unprepared(<<<'SQL'
            create or replace function protect_payment() returns trigger language plpgsql as $$
            begin
                raise exception 'payment_is_immutable' using errcode = '23514';
            end
            $$;
            SQL);
        if (Schema::hasColumn('payments', 'reversed_at')) {
            DB::statement('alter table payments drop constraint payments_reversal_check, drop column reversed_at, drop column reversed_by');
        }
    }

    /**
     * Trigger alokací z `create_payments` (pořadí zámků: doklad, pak platba). Se stornem počítá do zaplaceného
     * dokladu jen alokace nestornovaných plateb a na stornovanou platbu alokovat nedovolí. Storno souběžné se
     * zápisem nové platby je bezpečné: dokud storno není potvrzené, trigger stornovanou platbu ještě počítá.
     */
    private function guardAllocations(bool $reversed): void
    {
        $active = $reversed ? 'and p.reversed_at is null' : '';
        $refuseReversed = $reversed ? "if (select reversed_at from payments where company_id = NEW.company_id and id = NEW.payment_id) is not null then\n                    raise exception 'allocation_to_reversed_payment' using errcode = '23514';\n                end if;" : '';
        DB::unprepared(<<<SQL
            create or replace function guard_payment_allocation() returns trigger language plpgsql as \$\$
            declare
                payable bigint;
                paid bigint;
            begin
                select (totals->>'payable')::bigint into payable from documents
                    where company_id = NEW.company_id and id = NEW.document_id and state = 'issued' for no key update;
                if payable is null then
                    raise exception 'allocation_requires_issued_document' using errcode = '23514';
                end if;
                if (select coalesce(sum(a.amount), 0) from payment_allocations a join payments p on p.company_id = a.company_id and p.id = a.payment_id
                        where a.document_id = NEW.document_id and a.id <> NEW.id {$active}) + NEW.amount > payable then
                    raise exception 'allocations_exceed_document' using errcode = '23514';
                end if;
                select amount into paid from payments where company_id = NEW.company_id and id = NEW.payment_id for no key update;
                {$refuseReversed}
                if (select coalesce(sum(amount), 0) from payment_allocations where payment_id = NEW.payment_id and id <> NEW.id) + NEW.amount > paid then
                    raise exception 'allocations_exceed_payment' using errcode = '23514';
                end if;
                return NEW;
            end
            \$\$;
            SQL);
    }
};
