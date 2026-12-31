<?php

namespace Tests\Support\Outbound;

use App\Domain\Company\Company;
use App\Domain\CustomerPortal\Messages\PortalMessageLink;
use App\Domain\CustomerPortal\PortalLinks;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\Links\MessageLinkRef;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Jobs;
use Tests\Support\Outbound;

/** Zprávy s odkazem do portálu v testech (#277, dodatek ADR 0047): zařazení, token z adresy a hledání v databázi. */
final class LinkMessages
{
    /** Řemeslník vydá odkaz do portálu nové zakázky člověka `$person`; vrátí ID odkazu. */
    public static function issue(Company $company, string $person, string $key): string
    {
        return app(PortalLinks::class)->issueLinked(Outbound::tradesman($company), Jobs::create($company, $person), $person, $key);
    }

    /**
     * Řemeslník pošle zákazníkovi místnosti `$room` zprávu s odkazem `$link` (bez něj vydá odkaz do portálu nové zakázky
     * člověka `$person`) kanálem `$channel`; vrátí zařazenou zprávu.
     */
    public static function send(Company $company, string $room, string $person, string $channel, ?string $link = null): RoomMessage
    {
        $link ??= self::issue($company, $person, "test:{$room}:link");
        $content = app(MessageTemplates::class)->renderLinked(PortalLinkTemplate::NAME, new MessageLinkRef(PortalMessageLink::NAME, $link));
        $result = app(CustomerOutbox::class)->send(Outbound::tradesman($company), $room, $content, InitiatedBy::Tradesman, null, "test:{$room}:{$link}:message", via: $channel, reachableOnly: true);

        return Outbound::queued($company, $result);
    }

    /** Token z adresy odkazu do portálu v textu `$text`. */
    public static function token(string $text): string
    {
        return (string) Str::of($text)->match('#/p/([A-Za-z0-9_-]+)#');
    }

    /**
     * Sloupce všech tabulek databáze (všechna schémata kromě systémových; text, JSON, `bytea` i pole), ve kterých je
     * řetězec `$needle`. Čte vlastník databáze bez RLS; tabulky, které vlastník číst nesmí, vrátí jako `nečitelná`.
     *
     * @return list<string>
     */
    public static function storedIn(string $needle): array
    {
        $db = DB::connection(Connections::OWNER);
        $columns = $db->select(<<<'SQL'
            select c.table_schema, c.table_name, c.column_name, c.data_type
            from information_schema.columns c
            join information_schema.tables t on t.table_schema = c.table_schema and t.table_name = c.table_name and t.table_type = 'BASE TABLE'
            where c.table_schema not in ('pg_catalog', 'information_schema')
              and c.data_type in ('text', 'character varying', 'character', 'json', 'jsonb', 'bytea', 'ARRAY')
            SQL);
        $found = [];
        foreach ($columns as $column) {
            $table = "\"{$column->table_schema}\".\"{$column->table_name}\"";
            if (! $db->scalar('select has_table_privilege(?, \'select\')', [$table])) {
                $found[] = "{$column->table_schema}.{$column->table_name}: nečitelná";

                continue;
            }
            $value = $column->data_type === 'bytea' ? "encode(\"{$column->column_name}\", 'escape')" : "\"{$column->column_name}\"::text";
            if ($db->scalar("select exists(select 1 from {$table} where {$value} like ?)", ['%'.$needle.'%'])) {
                $found[] = "{$column->table_schema}.{$column->table_name}.{$column->column_name}";
            }
        }

        return array_values(array_unique($found));
    }
}
