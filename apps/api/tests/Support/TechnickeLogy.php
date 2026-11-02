<?php

namespace Tests\Support;

/**
 * Technické logy (ADR 0035): tabulky s `company_id`, které aplikace zapisuje mimo
 * `Actions::run` a chrání je `CompanyTable::enableLogRls`, ne `enableRls`. Testy oddělení
 * firem je vyjímají jménem a ověřují jejich vlastní tvar.
 */
final class TechnickeLogy
{
    public const array TABULKY = ['model_calls'];
}
