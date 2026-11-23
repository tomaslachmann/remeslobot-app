<?php

namespace App\Domain\Assistant\Tools\ReadReceipt;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\HardCap\HardCapReached;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Receipts\Receipts;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Fotka účtenky z rozhovoru jako náklad (#504 B1): `read_receipt(file_id)`. Fotku řemeslník poslal do
 * rozhovoru (záznam `file_user`), tah ji vidí jako `file_id` ve vstupu. Že jde o účtenku, pozná model tahu;
 * přečte ji a zapíše náklad {@see Receipts}. Výsledek pro model skládá {@see ReceiptOutcomeText}.
 *
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`). Opakované
 * volání s toutéž fotkou náklad nezdvojí: {@see Receipts} zapisuje pod klíčem fotky.
 */
final readonly class ReadReceiptTool implements TurnTool
{
    public const string NAME = 'read_receipt';

    /** TODO(#746): text pro model bez evalu; ověří ho živý běh v #504 B2. */
    private const string DESCRIPTION = 'Přečte fotku účtenky, kterou ti řemeslník poslal do rozhovoru (file_id ve vstupu), a zapíše ji jako náklad firmy. '
        .'Zavolej ho, když fotka je nebo může být účtenka, paragon nebo faktura za nákup; zakázku k ní vybere nástroj sám z otevřených zakázek. '
        .'Údaje z účtenky ber jen z výsledku nástroje, nic nedopočítávej ani nedomýšlej.';

    private const string FILE_DESCRIPTION = 'file_id fotky ze vstupu nebo z historie rozhovoru.';

    public const string NOT_FOUND = 'Tahle fotka tu není. Použij file_id fotky z rozhovoru.';

    /** Čtení účtenky je další volání modelu: nad tvrdým stropem útraty se nedělá, tah řemeslníka běží dál. */
    public const string OVER_CAP = 'Firma je nad tvrdým stropem útraty za AI, účtenky teď nečtu; fotka zůstává uložená v rozhovoru. Řekni to řemeslníkovi.';

    public function __construct(private Receipts $receipts) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => ['file_id' => ['type' => 'string', 'description' => self::FILE_DESCRIPTION]],
            'required' => ['file_id'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    /** Třída rizika je typ akce (ADR 0041): zápis nákladu nic neposílá ven, parťák ho udělá rovnou. */
    public function riskType(): string
    {
        return RecordCost::class;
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
        $fileId = $call->input['file_id'] ?? null;
        if (! is_string($fileId) || ! Str::isUuid($fileId)) {
            return ToolOutcome::error(self::NOT_FOUND);
        }
        if (HardCapReached::for($run->turn)) {
            return new ToolOutcome(self::OVER_CAP);
        }
        try {
            $outcome = $this->receipts->read($run->actor(), strtolower($fileId));
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(self::NOT_FOUND);
        }

        return ReceiptOutcomeText::of($outcome);
    }
}
