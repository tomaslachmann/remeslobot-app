<?php

namespace Tests\Support;

/**
 * Tabulky s `company_id` mimo RLS, které aplikace nevidí vůbec: čte a zapisuje je jen úzká funkce
 * SECURITY DEFINER a staré řádky maže retenční role. Testy oddělení firem je vyjímají jménem s důvodem
 * a ověřují jejich vlastní tvar (bez RLS, s firmou, aplikace bez práv).
 */
final class DefinerOnlyTables
{
    /** @var array<string, string> tabulka => důvod */
    public const array TABLES = [
        'inbound_deliveries' => 'evidence doručení webhooků bez osobních údajů; firmu zprávy poskytovatele musí najít před kontextem firmy (#241)',
    ];
}
