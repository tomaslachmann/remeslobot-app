<?php

use App\Support\Registry\Named;
use App\Support\Tenancy\CompanyTable;
use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Odchozí zprávy zákazníkovi (#36, datový model §5 a §9.4): stav, původ, okno na vrácení,
 * zadržení tichými hodinami a den firmy pro strop zahajovaných zpráv; režim „mluvím jen já“
 * u člověka a nastavení tichých hodin firmy.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('room_messages', function (Blueprint $table) {
            // Stav odchozí zprávy (§9.4); příchozí ho nemá.
            $table->string('status', 16)->nullable();
            $table->string('initiated_by', 16)->nullable();
            // Konec okna na vrácení: mail a SMS teď + 1 minuta, jinak teď.
            $table->timestampTz('dispatch_after', 6)->nullable();
            // Zahajovaná zpráva čeká na konec tichých hodin; před odesláním se přepočítá znovu.
            $table->timestampTz('held_until', 6)->nullable();
            // Okno zahajovaných zpráv podle obsahu (modul `MessageWindow`, výchozí okno firmy).
            $table->string('send_window', 32)->nullable();
            // Platí do: obsah, který po této chvíli nedává smysl (připomínka termínu po lhůtě), se neodešle.
            $table->timestampTz('valid_until', 6)->nullable();
            // Den firmy při zařazení, při převzetí k odeslání den odeslání: podle něj se počítá strop.
            $table->date('local_date')->nullable();
            $table->string('idempotency_key')->nullable();
            // Příchozí zpráva, na kterou odpověď odpovídá: komu a na jaký kontakt ji poslat.
            // Bez cizího klíče: výmaz člověka (#73) maže jeho zprávy, odpověď nic neblokuje.
            $table->uuid('reply_to_id')->nullable();
            // Kód důvodu posledního stavu (proč zpráva neodešla), pro krok v deníku.
            $table->string('status_reason', 32)->nullable();
            // Začíná text oznámením AI? Přidá ho až převzetí k odeslání, nejvýš jednou.
            $table->boolean('ai_disclosure')->default(false);
            // Řemeslník potvrdil „Poslat i tak?“: stáří ani přeověření pokus znovu nezastaví.
            $table->timestampTz('confirmed_at', 6)->nullable();
            // Šablona zprávy (stálé jméno), nebo návrh, kterým odpověď schválil řemeslník.
            $table->string('template', 32)->nullable();
            CompanyTable::foreign($table, 'proposal_id', 'proposals')->nullable();
            // Kdo schválil; bez cizího klíče, výmaz účtu nic neblokuje (jako proposals.answered_by).
            $table->uuid('approved_by')->nullable();
            // Pokus o odeslání (opakované odeslání jen po odpovědi řemeslníka) a dohledání v něm.
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->unsignedSmallInteger('lookups')->default(0);
            $table->timestampTz('delivered_at', 6)->nullable();
            $table->timestampTz('read_at', 6)->nullable();
            $table->unique(['company_id', 'idempotency_key']);
        });
        // Odchozí zprávy zapsané před #36 (jen testovací) dostanou stav odeslané odpovědi, ať CHECK
        // projde i na naplněné databázi.
        DB::statement(<<<'SQL'
            update room_messages m
            set status = 'sent', initiated_by = 'reply', dispatch_after = m.created_at, send_window = 'company',
                local_date = (m.created_at at time zone c.timezone)::date
            from companies c
            where c.id = m.company_id and m.direction = 'outbound' and m.status is null
            SQL);
        DB::statement("alter table room_messages add constraint room_messages_status_check check (status in ('queued', 'undone', 'dispatching', 'sent', 'unknown', 'delivered', 'read', 'failed', 'withdrawn'))");
        DB::statement("alter table room_messages add constraint room_messages_initiated_by_check check (initiated_by in ('assistant', 'tradesman', 'reply'))");
        DB::statement("alter table room_messages add constraint room_messages_template_check check (template ~ '".Named::PATTERN."')");
        DB::statement("alter table room_messages add constraint room_messages_send_window_check check (send_window ~ '".Named::PATTERN."')");
        DB::statement(<<<'SQL'
            alter table room_messages add constraint room_messages_outbound_check check (
                case direction
                    when 'inbound' then status is null and initiated_by is null and dispatch_after is null and local_date is null and send_window is null
                    else status is not null and initiated_by is not null and dispatch_after is not null and local_date is not null and send_window is not null
                end
            )
            SQL);
        // Strop zahajovaných zpráv počítá zprávy místnosti za den firmy.
        DB::statement('create index room_messages_initiated_day on room_messages (company_id, room_id, local_date) where initiated_by is not null');
        DB::statement("create index room_messages_outbound_pending on room_messages (status) where status in ('queued', 'dispatching', 'unknown')");

        // Zprávy, které je čas odeslat nebo dohledat, napříč firmami (příkaz `outbound:dispatch`).
        // Vrací jen ID; zpráva se čte a mění v kontextu své firmy pod RLS.
        DB::statement(<<<'SQL'
            create or replace function outbound_messages_due(due_before timestamptz, stale_before timestamptz, max_lookups integer, channels text[], max_rows integer)
            returns table (company_id uuid, id uuid)
            language sql stable security definer set search_path = pg_catalog, pg_temp
            as $$
                select m.company_id, m.id
                from public.room_messages m
                where m.status in ('queued', 'dispatching', 'unknown')
                  and m.channel = any(channels)
                  and (
                      (m.status = 'queued' and greatest(m.dispatch_after, coalesce(m.held_until, m.dispatch_after)) <= due_before)
                      or (m.status = 'dispatching' and m.updated_at < stale_before)
                      or (m.status = 'unknown' and m.lookups < max_lookups)
                  )
                order by m.dispatch_after, m.id
                limit max_rows
            $$
            SQL);
        DB::statement('revoke all on function outbound_messages_due(timestamptz, timestamptz, integer, text[], integer) from public');
        DB::statement('grant execute on function outbound_messages_due(timestamptz, timestamptz, integer, text[], integer) to '.Roles::APP);

        Schema::table('persons', function (Blueprint $table) {
            // „Mluvím jen já“ (`silent`): parťák zákazníkovi posílá jen šablonu předání.
            $table->string('reply_mode', 16)->default('normal');
        });
        DB::statement("alter table persons add constraint persons_reply_mode_check check (reply_mode in ('normal', 'silent'))");

        Schema::create('outbound_settings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            CompanyTable::scope($table);
            $table->unique('company_id');
            // Kdy parťák smí zákazníkovi sám zahájit zprávu (pracovní doba po dnech v týdnu).
            $table->jsonb('initiation_window');
            // Privilegium: smí připomínka termínu o víkendu, který řemeslník v okně zakázal? `null` = neodpověděl. TODO(#194)
            $table->boolean('weekend_reminders')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestampsTz();
        });
        CompanyTable::enableRls('outbound_settings');
    }

    public function down(): void
    {
        Schema::dropIfExists('outbound_settings');
        DB::statement('alter table persons drop constraint persons_reply_mode_check');
        Schema::table('persons', fn (Blueprint $table) => $table->dropColumn('reply_mode'));
        DB::statement('drop function outbound_messages_due(timestamptz, timestamptz, integer, text[], integer)');
        foreach (['status', 'initiated_by', 'template', 'send_window', 'outbound'] as $check) {
            DB::statement("alter table room_messages drop constraint room_messages_{$check}_check");
        }
        DB::statement('drop index room_messages_initiated_day');
        DB::statement('drop index room_messages_outbound_pending');
        Schema::table('room_messages', function (Blueprint $table) {
            $table->dropUnique(['company_id', 'idempotency_key']);
            $table->dropForeign(['company_id', 'proposal_id']);
            $table->dropIndex(['company_id', 'proposal_id']);
            $table->dropColumn(['status', 'initiated_by', 'dispatch_after', 'held_until', 'send_window', 'valid_until', 'local_date', 'idempotency_key', 'reply_to_id', 'status_reason', 'ai_disclosure', 'confirmed_at', 'template', 'proposal_id', 'approved_by', 'attempt', 'lookups', 'delivered_at', 'read_at']);
        });
    }
};
