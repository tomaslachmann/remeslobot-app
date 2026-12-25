<?php

namespace Tests\Support;

/**
 * Technické logy (ADR 0035): tabulky s `company_id`, které aplikace zapisuje mimo
 * `Actions::run` a chrání je `CompanyTable::enableLogRls`, ne `enableRls`. Testy oddělení
 * firem je vyjímají jménem a ověřují jejich vlastní tvar.
 */
final class TechnicalLogs
{
    public const array TABLES = ['model_calls', 'company_spend_days', 'assistant_turns', 'assistant_turn_steps', 'assistant_tool_records', 'geocoded_locations', 'sms_usages'];

    /**
     * Technické logy se stavem, který aplikace v kontextu firmy mění (`CompanyTable::enableUpdatableLogRls`),
     * a jediné sloupce, které měnit smí.
     *
     * @var array<string, list<string>>
     */
    public const array UPDATABLE = [
        'company_spend_days' => ['cost_microusd', 'estimated_calls', 'recovered_call_ids', 'unknown_usage_calls'],
        'sms_usages' => ['currency', 'parts', 'parts_source', 'price_micro'],
        'assistant_turns' => ['attempts', 'cancelled_at', 'cost_microusd', 'error', 'fallback_reason', 'input_tokens', 'last_input_id', 'model', 'outage_attempts', 'output_tokens', 'reopened_at', 'state', 'updated_at'],
        'assistant_turn_steps' => ['input_hash', 'result_hash'],
        'assistant_tool_records' => ['about', 'created_at', 'id', 'input', 'is_error', 'result'],
        'geocoded_locations' => ['expires_at', 'latitude', 'longitude'],
    ];
}
