<?php

namespace App\Domain\Assistant\Tools\ReadReceipt;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Receipts\Attachment\ReceiptRequest;
use App\Domain\Costs\Receipts\Receipts;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Fotka účtenky z rozhovoru jako náklad (#504 B1): `read_receipt(file_id, job_id?)`. Fotku řemeslník poslal do
 * rozhovoru (záznam `file_user`), tah ji vidí jako `file_id` ve vstupu. Že jde o účtenku, pozná model tahu;
 * přečte ji a zapíše náklad {@see Receipts}. Výsledek pro model skládá {@see ReceiptOutcomeText}.
 *
 * Čte i nad tvrdým stropem útraty (orchestrátor 23. 11. 2026 v review #1439): čtení stojí zlomek tahu, který nad
 * stropem běží dál, a strop omezuje jen to, co jde k zákazníkům; útrata se zapisuje do `model_calls`.
 *
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`). Opakované
 * volání s toutéž fotkou náklad nezdvojí: {@see Receipts} zapisuje pod klíčem fotky.
 */
final readonly class ReadReceiptTool implements TurnTool
{
    public const string NAME = 'read_receipt';

    /** TODO(#746): text pro model bez evalu; ověřený živým během v #504 B2 (Haiku, účtenka a doptání na zakázku). */
    private const string DESCRIPTION = 'Přečte fotku z rozhovoru jako samostatnou účtenku, nebo ji doloží k dřívějšímu nákladu. '
        .'Pokud řemeslník říká, že fotkou dokládá dřívější náklad, použij známé cost_id nebo zavolej mode attach s ověřeným job_id, pokud ho znáš. '
        .'Nástroj připojí fotku k jednoznačnému cíli hned a zachová zapsanou částku. Rozdíl jen oznam. '
        .'Při výběru čísla z nabídky použij file_id a candidate_number, seznam znovu nehledej. Mode find jen zobrazí kandidáty. Mode new použij po výslovném pokynu k novému zápisu. '
        .'Pouze na samostatný výslovný pokyn po doložení pošli file_id a amount_choice receipt, aby se použila částka z doložené fotky. '
        .'Zapsané údaje ber z výsledku a nic nedopočítávej.';

    private const string FILE_DESCRIPTION = 'file_id fotky ze vstupu nebo z historie rozhovoru.';

    private const string JOB_DESCRIPTION = 'ID zakázky, ke které účtenka patří, jen když ji řemeslník řekl (z výsledku hledání nebo kontextu); jinak vynech.';

    public const string NO_JOB = 'Tuhle zakázku ve firmě nenajdu, účtenka se nečetla. Pošli job_id zakázky, kterou řemeslník řekl, nebo job_id vynech.';

    public const string NOT_FOUND = 'Tahle fotka tu není. Použij file_id fotky z rozhovoru.';

    public const string NO_TARGET = 'Fotku nebo tenhle náklad tu nenajdu. Nic se nezapsalo.';

    public const string INVALID_TARGET = 'Náklad se nezapsal. Vyber jeden cíl doložení, nebo si nech vypsat kandidáty.';

    public function __construct(private Receipts $receipts) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode([
            'type' => 'object',
            'properties' => [
                'file_id' => ['type' => 'string', 'description' => self::FILE_DESCRIPTION],
                'job_id' => ['type' => 'string', 'description' => self::JOB_DESCRIPTION],
                'cost_id' => ['type' => 'string', 'description' => 'ID známého nákladu z rozhovoru nebo kandidátů. Pošli jen pro doložení.'],
                'mode' => ['type' => 'string', 'enum' => ReceiptRequest::MODES, 'description' => 'attach je výslovné doložení k dřívějšímu nákladu, pokud je kandidát jediný. find jen vypíše kandidáty. new je výslovný samostatný náklad.'],
                'amount_choice' => ['type' => 'string', 'enum' => ReceiptRequest::AMOUNT_CHOICES, 'description' => 'receipt použije částku a měnu z již doložené fotky. Pošli jen na samostatný výslovný pokyn po doložení. Stačí spolu s file_id.'],
                'candidate_number' => ['type' => 'integer', 'description' => 'Číslo, které řemeslník vybral z předchozí nabídky pro tuto fotku. Pošli s file_id, bez cost_id, mode a amount_choice.'],
            ],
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
        // Zakázku, kterou řemeslník řekl, ověří kód jako u `record_payment`; model ji jen předá.
        $jobId = JobPerson::knownJobId($call, $run->turn);
        if (($call->input['job_id'] ?? null) !== null && $jobId === null) {
            return ToolOutcome::error(self::NO_JOB);
        }
        $costId = $call->input['cost_id'] ?? null;
        $mode = $call->input['mode'] ?? null;
        $choice = $call->input['amount_choice'] ?? null;
        $number = $call->input['candidate_number'] ?? null;
        if (($costId !== null && (! is_string($costId) || ! Str::isUuid($costId)))
            || ($choice !== null && ! in_array($choice, ReceiptRequest::AMOUNT_CHOICES, true))
            || ($mode !== null && (! in_array($mode, ReceiptRequest::MODES, true) || $costId !== null || $choice !== null || $number !== null))
            || ($number !== null && (! is_int($number) || $number < 1 || $costId !== null || $choice !== null))) {
            return ToolOutcome::error(self::INVALID_TARGET);
        }
        $request = new ReceiptRequest(
            $run->turn->lastInput(), $run->turn->id, $run->turn->afterInputId,
            $costId === null ? null : strtolower($costId), $mode, $choice, $number,
        );
        try {
            $outcome = $this->receipts->read($run->actor(), strtolower($fileId), $request, $jobId);
        } catch (ModelNotFoundException) {
            return ToolOutcome::error($request->attaches() ? self::NO_TARGET : self::NOT_FOUND);
        }

        return ReceiptOutcomeText::of($outcome);
    }
}
