<?php

namespace App\Domain\Assistant\Tools\Calculate;

use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Calculate\Operations\CalculationOperations;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\SourcedResult;
use App\Domain\Assistant\Tools\SumsMoney;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Units\Money\MoneyInput;

/**
 * Kalkulačka `calculate` (#1890, zakladatel 9. 12. 2026: „Vsak mame nastroj na počty, v tom pripade muze“,
 * „Ano, přes nástroj“): Bára dá částky známé z nástrojů nebo od řemeslníka, kód je sečte, odečte nebo
 * vynásobí a výsledek smí říct. Počítá kód celočíselně v haléřích ({@see ExactAmount}), model nikdy; druhy
 * výpočtu jsou moduly v {@see CalculationOperations}. Částky bere jako číslo, jak zní ({@see MoneyInput}, #2069), a vrací
 * jen ve tvaru k vyslovení: haléře modelu nejdou. Výsledek je oporou kontroly částek jako výsledek
 * každého jiného nástroje tahu ({@see CheckFacts::results()}), kontrola o kalkulačce nic neví. Zákazník nástroj nemá.
 */
final readonly class CalculateTool implements Free, SumsMoney
{
    public const string NAME = 'calculate';

    private const string USE = 'Vypočetl to kód, ty nic nepřepočítávej ani nezaokrouhluj. Částka tak, jak se řekne, je v phrase; smíš ji říct.';

    /** Rada modelu u záporné částky: rozdíl je operace, ne znaménko. TODO(#746): změna textu pro model bez evalu. */
    public const string NEGATIVE = 'Nic se nespočítalo: částky zadávej kladné, jak zní; odečíst jde jen operací subtract (první minus druhá).';

    private Tool $definition;

    public function __construct(private CalculationOperations $operations)
    {
        $this->definition = new Tool(
            self::NAME,
            'Spočítá částky: součet, rozdíl, násobek nebo podíl. Použij ho, když chceš říct částku, kterou bys jinak sama dopočítávala z částek '
                .'z výsledků nástrojů v tomhle tahu nebo ze slov řemeslníka; sama nepočítej. Výsledek smíš říct. Částky z dřívějších tahů mu nedávej, '
                .'nemají oporu, a nic si nedomýšlej. Součet záznamů ze šuplíku ti dá get_total, ne calculate. Druhy: '
                .implode('; ', array_map(fn ($operation) => $operation->description(), $operations->all())).'.',
            json_encode(['type' => 'object', 'properties' => [
                'operation' => ['type' => 'string', 'enum' => $operations->names(), 'description' => 'Druh výpočtu.'],
                'amounts' => ['type' => 'array', 'items' => MoneyInput::schema('Jedna částka.'), 'description' => 'Částky v pořadí podle druhu výpočtu.'],
                'quantity' => ['type' => 'string', 'description' => 'Jen u multiply a divide: množství nebo dělitel jako desetinné číslo s tečkou, třeba "2.5".'],
            ], 'required' => ['operation', 'amounts']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        );
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return $this->definition;
    }

    public function riskType(): string
    {
        return self::class;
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
        $input = $call->input;
        $operation = is_string($input['operation'] ?? null) ? $this->operations->find($input['operation']) : null;
        $said = $input['amounts'] ?? null;
        // Převod jednou, u vstupu: operace dál počítají v haléřích.
        $amounts = is_array($said) && array_is_list($said) ? array_map(MoneyInput::minorUnits(...), $said) : null;

        if ($operation === null) {
            return ToolOutcome::error('Neznámý druh výpočtu. Použij: '.implode(', ', $this->operations->names()).'.');
        }
        if ($amounts === null || $amounts === []) {
            return ToolOutcome::error('amounts musí být neprázdný seznam částek.');
        }
        if (array_filter($said, fn (mixed $value) => (is_int($value) || is_float($value)) && $value < 0) !== []) {
            return ToolOutcome::error(self::NEGATIVE);
        }
        if (in_array(null, $amounts, true)) {
            return ToolOutcome::error('Nic se nespočítalo: '.MoneyInput::INVALID);
        }
        /** @var list<int> $amounts */
        $quantity = $input['quantity'] ?? null;
        if ($quantity !== null && ! is_string($quantity)) {
            return ToolOutcome::error('quantity musí být řetězec s desetinným číslem, třeba "2.5".');
        }

        try {
            $result = $operation->calculate($amounts, $quantity);
        } catch (Rejection $rejection) {
            return ToolOutcome::error($rejection->reasonCode === 'amount_out_of_range' ? 'Výsledek je moc velký, nic se nespočítalo. Zkontroluj částky a množství.' : $rejection->getMessage());
        }

        return SourcedResult::of(self::NAME, [
            'operation' => $operation->name(),
            'currency' => 'CZK',
            'phrase' => SpokenAmount::of($result),
            'use' => self::USE,
        ]);
    }
}
