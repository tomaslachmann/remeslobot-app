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
use App\Domain\Costs\Receipts\Receipts;
use App\Domain\Jobs\Job;
use App\Support\Tenancy\CompanyContext;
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
    private const string DESCRIPTION = 'Přečte fotku, kterou ti řemeslník poslal do rozhovoru (file_id ve vstupu), a když je to účtenka, paragon nebo faktura za nákup, zapíše ji jako náklad firmy. '
        .'Fotku sama nevidíš, máš jen její file_id: když řemeslník neřekl, co na ní je, zavolej nástroj, pozná to sám. Když řemeslník řekl, ke které zakázce účtenka patří, pošli její job_id; jinak zakázku vybere nástroj z otevřených zakázek. '
        .'Údaje z účtenky ber jen z výsledku nástroje a řekni je tak, jak jsou; nic nedopočítávej ani nedomýšlej.';

    private const string FILE_DESCRIPTION = 'file_id fotky ze vstupu nebo z historie rozhovoru.';

    private const string JOB_DESCRIPTION = 'ID zakázky, ke které účtenka patří, jen když ji řemeslník řekl (z výsledku hledání nebo kontextu); jinak vynech.';

    public const string NO_JOB = 'Tuhle zakázku ve firmě nenajdu, účtenka se nečetla. Pošli job_id zakázky, kterou řemeslník řekl, nebo job_id vynech.';

    public const string NOT_FOUND = 'Tahle fotka tu není. Použij file_id fotky z rozhovoru.';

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
        $jobId = JobPerson::jobId($call);
        $known = $jobId !== null && CompanyContext::run($run->turn->companyId, fn (): bool => Job::query()->whereKey($jobId)->exists());
        if (($call->input['job_id'] ?? null) !== null && ! $known) {
            return ToolOutcome::error(self::NO_JOB);
        }
        try {
            $outcome = $this->receipts->read($run->actor(), strtolower($fileId), $jobId);
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(self::NOT_FOUND);
        }

        return ReceiptOutcomeText::of($outcome);
    }
}
