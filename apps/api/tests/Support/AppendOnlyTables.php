<?php

namespace Tests\Support;

/**
 * Firemní tabulky jen pro připisování (ADR 0038): chrání je `CompanyTable::appendOnly`, ne
 * `enableRls`. Aplikace v nich čte a v akci přidává, měnit ani mazat nesmí. Testy oddělení
 * firem je vyjímají jménem a ověřují jejich vlastní tvar.
 */
final class AppendOnlyTables
{
    public const array TABLES = ['domain_events', 'erasure_ledger'];
}
