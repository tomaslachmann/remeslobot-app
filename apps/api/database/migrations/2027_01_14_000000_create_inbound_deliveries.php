<?php

use App\Support\Tenancy\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Evidence doručení webhooků poskytovatelů (#241): která firma dostala zprávu poskytovatele
 * `(provider, provider_message_id)`. Zopakovaný webhook tak po změně přidělení čísla nedojde do druhé
 * firmy. Bez osobních údajů (žádné číslo, adresa ani text) a mimo RLS: aplikace tabulku nevidí, zná ji
 * jen úzká funkce `inbound_delivery_company`. Společná pro kanály, e-mail ji použije taky (#242).
 * Retence `vonage.inbound_delivery_retention_hours` (ADR 0040), řádky zanikají i s firmou.
 */
return new class extends Migration
{
    public function up(): void
    {
        Roles::assertMigratable(DB::connection(), 'inbound_deliveries', [Roles::APP, Roles::RETENTION]);
        $app = DB::getQueryGrammar()->wrap(Roles::APP);

        DB::statement(<<<'SQL'
            create table public.inbound_deliveries (
                provider varchar(32) not null,
                provider_message_id varchar(255) not null,
                company_id uuid not null references public.companies (id) on delete cascade,
                created_at timestamptz not null default now(),
                primary key (provider, provider_message_id)
            )
            SQL);
        DB::statement('create index inbound_deliveries_company_id_index on public.inbound_deliveries (company_id)');
        // Výchozí práva by tabulku aplikaci otevřela; pod RLS není, proto nesmí ani číst.
        DB::statement("revoke all on public.inbound_deliveries from {$app}");
        // Řádky po retenci maže `model:prune` pod retenční rolí (ADR 0040).
        DB::statement('grant select, delete on public.inbound_deliveries to '.DB::getQueryGrammar()->wrap(Roles::RETENTION));

        // Firma, které zpráva poskytovatele patří. První doručení s firmou ji zapíše, každé další
        // dostane tu zapsanou; bez zápisu a bez kandidáta vrátí `null`.
        DB::statement(<<<'SQL'
            create function public.inbound_delivery_company(delivery_provider text, delivery_message_id text, candidate uuid) returns uuid
            language plpgsql volatile security definer set search_path = pg_catalog, pg_temp
            as $$
            declare
                pinned uuid;
            begin
                if candidate is not null then
                    insert into public.inbound_deliveries (provider, provider_message_id, company_id)
                    values (delivery_provider, delivery_message_id, candidate)
                    on conflict (provider, provider_message_id) do nothing;
                end if;
                select d.company_id into pinned from public.inbound_deliveries d
                where d.provider = delivery_provider and d.provider_message_id = delivery_message_id;

                return pinned;
            end
            $$
            SQL);
        DB::statement('revoke all on function public.inbound_delivery_company(text, text, uuid) from public');
        DB::statement("grant execute on function public.inbound_delivery_company(text, text, uuid) to {$app}");
    }

    public function down(): void
    {
        DB::statement('drop function public.inbound_delivery_company(text, text, uuid)');
        DB::statement('drop table public.inbound_deliveries');
    }
};
