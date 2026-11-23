<?php

use App\Support\Tenancy\CompanyTable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Platba a její alokace na doklady (CONTEXT: Platba, Stav úhrady; ADR 0004 a 0039, #52). Platba je samostatný
 * záznam se zdrojem, částkou a dnem; k dokladům se přiřazuje přes `payment_allocations` (M:N). Stav úhrady se
 * nikam nezapisuje, odvozuje se z alokací (`DocumentBilling`). Součet alokací dokladu nepřekročí jeho částku
 * k úhradě a součet alokací platby její částku: hlídá to trigger alokací pod zámkem dokladu a platby, takže to
 * neobejde ani souběh, ani zápis mimo akci. Částku platby pod alokace nikdo nesníží, protože zapsanou platbu
 * nejde změnit ani smazat (trigger `payment_immutable`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->string('source', 16);
            $table->bigInteger('amount');
            $table->char('currency', 3);
            $table->date('paid_on');
            // Původ ruční platby: kdo a kdy řekl, že dostal zaplaceno („řekl jsi 9:14“). Účet bez cizího klíče
            // jako `domain_events.actor_id`: záznam o penězích nesmí zablokovat výmaz uživatele.
            $table->uuid('told_by')->nullable();
            $table->timestampTz('told_at')->nullable();
            $table->integer('version')->default(1);
            $table->timestampsTz();
        });
        DB::statement("alter table payments add constraint payments_source_check check (source in ('manual', 'bank')), add check (amount > 0 and amount <= 9007199254740991), add check (currency = 'CZK'), add check (version >= 1)");
        DB::statement("alter table payments add constraint payments_manual_origin_check check (source <> 'manual' or (told_by is not null and told_at is not null))");
        CompanyTable::enableRls('payments');
        $this->protectPayments();

        Schema::create('payment_allocations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            CompanyTable::foreign($table, 'payment_id', 'payments', index: false);
            CompanyTable::foreign($table, 'document_id', 'documents');
            $table->bigInteger('amount');
            $table->timestampsTz();
            $table->unique(['company_id', 'payment_id', 'document_id']);
        });
        DB::statement('alter table payment_allocations add check (amount > 0)');
        CompanyTable::enableRls('payment_allocations');
        $this->guardAllocations();
    }

    /**
     * Zapsaná platba se nemění ani nemaže (zakladatel 23. 11. 2026 k #52: „platba se nemaže, označí se jako
     * stornovaná“). Úklid testů (rollback transakce nebo TRUNCATE) řádkový trigger nespustí a `db:wipe` tabulku
     * dropne. Výmaz firmy v aplikaci není; až vznikne, musí s neměnností plateb počítat.
     */
    private function protectPayments(): void
    {
        DB::unprepared(<<<'SQL'
            create function protect_payment() returns trigger language plpgsql as $$
            begin
                -- TODO(#52): storno platby (část C) bude označení, ne smazání: tady se povolí UPDATE jen sloupců
                -- storna na dosud nestornované platbě; částka, zdroj a původ zůstanou neměnné.
                raise exception 'payment_is_immutable' using errcode = '23514';
            end
            $$;
            create trigger payment_immutable before update or delete on payments
                for each row execute function protect_payment();
            SQL);
    }

    /**
     * Alokace jen na vystavený doklad a nejvýš do jeho částky k úhradě (`totals.payable`) i do částky platby.
     * Zámek dokladu i platby serializuje souběžné alokace; dobropis má částku zápornou, takže na něj žádná
     * alokace neprojde. Funkce není SECURITY DEFINER: čte pod RLS volajícího a složené klíče drží firmu.
     *
     * Pořadí zámků: vždy doklad, pak platba. Ruční platba alokuje jeden doklad, takže deadlock nehrozí. Budoucí
     * párování z banky, které jednu platbu alokuje na víc dokladů, musí alokace vkládat seřazené podle
     * `document_id`; jinak dvě transakce zamknou doklady v opačném pořadí a skončí deadlockem.
     */
    private function guardAllocations(): void
    {
        DB::unprepared(<<<'SQL'
            create function guard_payment_allocation() returns trigger language plpgsql as $$
            declare
                payable bigint;
                paid bigint;
            begin
                select (totals->>'payable')::bigint into payable from documents
                    where company_id = NEW.company_id and id = NEW.document_id and state = 'issued' for no key update;
                if payable is null then
                    raise exception 'allocation_requires_issued_document' using errcode = '23514';
                end if;
                if (select coalesce(sum(amount), 0) from payment_allocations where document_id = NEW.document_id and id <> NEW.id) + NEW.amount > payable then
                    raise exception 'allocations_exceed_document' using errcode = '23514';
                end if;
                select amount into paid from payments where company_id = NEW.company_id and id = NEW.payment_id for no key update;
                if (select coalesce(sum(amount), 0) from payment_allocations where payment_id = NEW.payment_id and id <> NEW.id) + NEW.amount > paid then
                    raise exception 'allocations_exceed_payment' using errcode = '23514';
                end if;
                return NEW;
            end
            $$;
            create trigger payment_allocations_within_amounts before insert or update on payment_allocations
                for each row execute function guard_payment_allocation();
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_allocations');
        Schema::dropIfExists('payments');
        DB::statement('drop function if exists guard_payment_allocation()');
        DB::statement('drop function if exists protect_payment()');
    }
};
