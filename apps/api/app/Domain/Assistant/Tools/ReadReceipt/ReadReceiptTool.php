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
use App\Domain\Costs\Receipts\Lines\ReceiptLines;
use App\Domain\Costs\Receipts\Receipts;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Fotka účtenky z rozhovoru (#504 B1, #1461): `read_receipt(file_id, job_id?, cost_id?, mode?)`. S `mode lines` vrátí
 * položky účtenky, která už je u nákladu ({@see ReceiptLines}, #1463). Fotku řemeslník
 * poslal do rozhovoru (záznam `file_user`), tah ji vidí jako `file_id` ve vstupu i v historii. Že jde o účtenku,
 * pozná model tahu; nástroj ji přečte a zapíše jako náklad, nebo ji doloží k nákladu z věty {@see Receipts}.
 * Výsledek pro model skládá {@see ReceiptOutcomeText}.
 *
 * `cost_id` z dřívějších tahů má Bára z paměti nástrojů (#1660); nástroj ho při zápisu ověří proti databázi. Navíc
 * je znovuvstupní jako pojistka: každé volání se stejným `file_id` vrátí aktuální stav fotky i s `cost_id` a platné
 * další kroky; nic nezdvojí a fotku podruhé nečte.
 *
 * Čte i nad tvrdým stropem útraty (orchestrátor 23. 11. 2026 v review #1439): čtení stojí zlomek tahu, který nad
 * stropem běží dál, a strop omezuje jen to, co jde k zákazníkům; útrata se zapisuje do `model_calls`.
 *
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`).
 */
final readonly class ReadReceiptTool implements TurnTool
{
    public const string NAME = 'read_receipt';

    /** TODO(#746): text pro model bez evalu; ověřený živým během v #1461 (Haiku, scény A až H v PR #1472), v #1664 a v #1699 (fotka firmy bez nákladů 10 z 10 bez otázky před čtením). */
    private const string DESCRIPTION = 'Fotka účtenky z rozhovoru. Když řemeslník sám neřekl, kam fotka patří, zavolej ji nejdřív jen s file_id (a s job_id, když řemeslník řekl zakázku), i když nevíš, jestli je to nový nákup, nebo doklad k dřívějšímu nákladu: '
        .'o téhle volbě nerozhoduj ani se na ni neptej předem, rozhodneš ji podle výsledku čtení. Nástroj fotku přečte a podle toho, co z ní a z nákladů firmy vyjde, ji zapíše jako novou účtenku, '
        .'nebo ji doloží k dřívějšímu nákladu, který řemeslník řekl větou, nebo nic nezapíše, vrátí možné náklady a řekne další krok. Když není žádný náklad bez dokladu, ke kterému by fotka mohla patřit, zapíše ji rovnou jako novou účtenku. '
        .'Řekl-li řemeslník předem, že fotka je doklad k dřívějšímu nákladu, pošli rovnou mode attach (s cost_id, když ho máš); fotku v tom volání přečte také. '
        .'Stejné volání kdykoli později vrátí aktuální stav té fotky i s cost_id; fotka se podruhé nečte ani nezapíše. '
        .'mode attach: řemeslník řekl nebo potvrdil („jo, to je ono“), že fotka je doklad k nákladu, který už dřív zapsal; cost_id k tomu znát nemusíš, zapsaná částka se nemění. '
        .'mode new: řemeslník řekl, že je to jiný, nový nákup, nebo to z výsledku čtení vyplynulo. '
        .'mode use_receipt_amount: fotka už u nákladu je a řemeslník výslovně řekl, že má místo zapsané částky platit částka z účtenky („vezmi to podle účtenky“); clarify_cost tohle neumí. '
        .'mode detach: řemeslník řekl, že fotka k nákladu, u kterého je, nepatří. '
        .'mode lines: řemeslník chce jednotlivé položky z účtenky, která už je u nákladu (třeba aby je přeúčtoval zákazníkovi); nástroj je přečte jen poprvé a vrátí je s číslem položky (item), náklad se nemění. '
        .'Zápis účtenky položky nevrací, ale jdou přečíst hned po něm: chce-li řemeslník účtenku zapsat a zároveň slyšet položky, zavolej v tomtéž tahu nejdřív read_receipt jen s file_id a po zápisu znovu s mode lines. '
        .'Zakázku v otevřených zakázkách z výsledku poznáš podle názvu i podle zákazníka (customer_name). '
        .'Údaje ber z výsledku a nic nedopočítávej.';

    private const string FILE_DESCRIPTION = 'file_id fotky ze vstupu nebo z historie rozhovoru.';

    private const string JOB_DESCRIPTION = 'ID zakázky, ke které účtenka patří, jen když ji řemeslník řekl (z výsledku hledání nebo kontextu); jinak null.';

    private const string COST_DESCRIPTION = 'cost_id nákladu z výsledku read_receipt nebo record_cost, ke kterému fotka podle řemeslníka patří; jinak null.';

    private const string MODE_DESCRIPTION = 'null při prvním čtení, když řemeslník předem neřekl, kam fotka patří; jinak: attach = fotka je doklad k nákladu, který už zapsal; new = jiný, nový nákup; '
        .'use_receipt_amount = přepiš zapsanou částku částkou z účtenky; detach = fotka k nákladu, u kterého je, nepatří; lines = položky z účtenky u nákladu.';

    public const string NO_JOB = 'Tuhle zakázku ve firmě nenajdu, účtenka se nečetla. Pošli job_id zakázky, kterou řemeslník řekl, nebo job_id vynech.';

    public const string NOT_FOUND = 'Tahle fotka tu není. Použij file_id fotky z rozhovoru.';

    public const string NO_TARGET = 'Tenhle náklad nebo fotku tu nenajdu, nic se nezměnilo. Zavolej read_receipt jen s file_id fotky z rozhovoru, vrátí její aktuální stav i s cost_id.';

    public const string INVALID_TARGET = 'Nic se nezměnilo. Pošli buď cost_id nákladu, ke kterému fotka patří, nebo mode new pro nový nákup, ne obojí.';

    public function __construct(private Receipts $receipts, private ReceiptLines $receiptLines) {}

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
                'job_id' => ['type' => ['string', 'null'], 'description' => self::JOB_DESCRIPTION],
                'cost_id' => ['type' => ['string', 'null'], 'description' => self::COST_DESCRIPTION],
                'mode' => ['type' => ['string', 'null'], 'enum' => [...ReceiptRequest::MODES, ReceiptLines::MODE, null], 'description' => self::MODE_DESCRIPTION],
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
        // Nepovinný údaj posílá model i jako text „null“ nebo prázdný: to je vynechaný údaj, ne chybné ID.
        $given = fn (string $key): mixed => in_array($call->input[$key] ?? null, ['', 'null'], true) ? null : ($call->input[$key] ?? null);
        $mode = $given('mode');
        if ($mode === ReceiptLines::MODE) {
            return $this->lines($run, strtolower($fileId));
        }
        // Zakázku, kterou řemeslník řekl, ověří kód jako u `record_payment`; model ji jen předá.
        $jobId = $given('job_id') === null ? null : JobPerson::knownJobId($call, $run->turn);
        if ($given('job_id') !== null && $jobId === null) {
            return ToolOutcome::error(self::NO_JOB);
        }
        $costId = $given('cost_id');
        if ($costId !== null && (! is_string($costId) || ! Str::isUuid($costId))) {
            return ToolOutcome::error(self::NO_TARGET);
        }
        // Hodnoty `mode` hlídá schéma nástroje dřív, než nástroj běží.
        if ($costId !== null && $mode === ReceiptRequest::NEW) {
            return ToolOutcome::error(self::INVALID_TARGET);
        }
        $request = new ReceiptRequest($run->turn->lastInput(), $run->turn->afterInputId, $costId === null ? null : strtolower($costId), is_string($mode) ? $mode : null);
        try {
            $outcome = $this->receipts->read($run->actor(), strtolower($fileId), $request, $jobId);
        } catch (ModelNotFoundException) {
            return ToolOutcome::error($costId === null ? self::NOT_FOUND : self::NO_TARGET);
        }

        return ReceiptOutcomeText::of($outcome);
    }

    /** Položky účtenky u nákladu (#1463): zakázku ani náklad nemění, proto `job_id` a `cost_id` nepotřebuje. */
    private function lines(ToolRun $run, string $fileId): ToolOutcome
    {
        try {
            $outcome = $this->receiptLines->read($run->actor(), $fileId);
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(self::NOT_FOUND);
        }

        // Kde je položka přeúčtovaná (#1465), se čte ve firmě tahu.
        return CompanyContext::run($run->turn->companyId, fn () => ReceiptLinesText::of($outcome));
    }
}
