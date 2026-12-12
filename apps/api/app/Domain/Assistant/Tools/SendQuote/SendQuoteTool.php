<?php

namespace App\Domain\Assistant\Tools\SendQuote;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\DraftQuote\QuoteJob;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Drawer\Records\Quotes\QuotesRecordKind;
use App\Domain\Drawer\Records\RecordAddress;
use App\Domain\Proposals\Actions\RaiseProposal;

/**
 * Odeslání nabídky z věty řemeslníka `send_quote(quote_id)` (#1531, story #47): „pošli to Novákovi“. Bára pošle nabídku
 * z výsledku `draft_quote` (nebo adresu `quotes/…`) a kód založí kartu „Poslat nabídku?“ nad její poslední verzí
 * ({@see QuoteSendCards}); nabídka odejde až po souhlasu s podpisem, nikdy rovnou, i s povolenou oblastí. Karta, kterou
 * by odeslání odmítlo (odhad sazby DPH, už odeslaná verze, přijatá nabídka), nevznikne a Bára dostane důvod.
 *
 * Třída nástroje je založení karty; nabídku odešle až příkaz po souhlasu. Jen v režimu řemeslník; vlastníka od člena
 * nástroj nerozlišuje.
 */
final readonly class SendQuoteTool implements TurnTool
{
    public const string NAME = 'send_quote';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne poslat zákazníkovi cenovou nabídku, když ti řemeslník řekl, ať ji pošleš. '
        .'Pošli quote_id nabídky z výsledku draft_quote. Pošle se její poslední verze; když ji pak upravíš přes draft_quote, zavolej send_quote znovu. '
        .'Nabídka neodejde hned, až po jeho souhlasu. '.CardAnswerHints::IN_PHONE_SIGNED.' '
        .'Dokud neschválí, neříkej, že nabídka odešla. Částku a platnost ti vrátí nástroj; řekni je tak, jak jsou.';

    public function __construct(private QuoteSendCards $cards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'quote_id' => ['type' => 'string', 'description' => 'ID nabídky z výsledku draft_quote (nebo adresa quotes/…).'],
            ],
            'required' => ['quote_id'],
        ], StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        // Nástroj jen zakládá kartu; nabídku odešle až příkaz po souhlasu s podpisem.
        return RaiseProposal::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return QuoteJob::customerOf(self::quoteId($call), $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $id = self::quoteId($call);

        return $id === null ? ToolOutcome::error(QuoteSendCards::NOT_PROPOSED.QuoteSendCards::NO_QUOTE) : $this->cards->raise($call, $run, $id);
    }

    /** `quote_id` z volání (ID nebo adresa `quotes/…`), nebo `null`. */
    private static function quoteId(ToolCall $call): ?string
    {
        $given = $call->input['quote_id'] ?? null;

        return is_string($given) ? RecordAddress::idOf($given, QuotesRecordKind::NAME) : null;
    }
}
