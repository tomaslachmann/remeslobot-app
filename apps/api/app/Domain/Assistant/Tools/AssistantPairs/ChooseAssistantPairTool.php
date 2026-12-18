<?php

namespace App\Domain\Assistant\Tools\AssistantPairs;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Actions\ChooseAssistantPair;
use App\Domain\Company\Persona\Pairs\AssistantPair;

/**
 * Zápisový nástroj `choose_assistant_pair(pair)` (#1649): řemeslník ťukl na jednu z nabídnutých dvojic jméno a hlas
 * ({@see OfferAssistantPairsTool}) nebo ji řekl větou; Bára ji zapíše rovnou, bez karty (přímá volba, `FreeForUser`).
 * Klíč je z výčtu {@see AssistantPair}, jiný schéma nepustí. Od další zprávy mluví Bára novým jménem i rodem.
 * Jen v rozhovoru s řemeslníkem.
 */
final readonly class ChooseAssistantPairTool implements TurnTool
{
    public const string NAME = 'choose_assistant_pair';

    /** TODO(#746): text pro model bez evalu. */
    private const string DESCRIPTION = 'Zapíše dvojici jméno a hlas, kterou si řemeslník vybral z nabídky (ťuknutím nebo větou). Volej hned, bez ptaní na potvrzení. '
        .'Od tvé další zprávy se jmenuješ a mluvíš podle ní; v téhle odpovědi mu ještě jednou větou potvrď, jak se teď jmenuješ.';

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(StrictSchema::object([
            'pair' => ['type' => 'string', 'enum' => array_column(AssistantPair::cases(), 'value'), 'description' => 'Klíč vybrané dvojice z nabídky.'],
        ]), StrictSchema::JSON_FLAGS));
    }

    public function riskType(): string
    {
        return ChooseAssistantPair::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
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
        $pair = $call->input['pair'] ?? null;
        $result = app(Actions::class)->run($run->actor(), new ChooseAssistantPair(is_string($pair) ? $pair : ''), $run->idempotencyKey);
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, "Nic se nezapsalo: {$result->reason}");
        }
        $name = $result->data['name'] ?? '';

        return ToolOutcome::fromAction($result, 'Uloženo: od další zprávy se jmenuješ '.(is_string($name) ? $name : '').'.');
    }
}
