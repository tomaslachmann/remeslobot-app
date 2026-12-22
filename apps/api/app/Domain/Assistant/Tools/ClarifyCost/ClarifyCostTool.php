<?php

namespace App\Domain\Assistant\Tools\ClarifyCost;

use App\Domain\Actions\Actions;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ReadReceipt\ReceiptOutcomeText;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Costs\Actions\ClarifyCost;
use App\Domain\Costs\Actions\CorrectCost;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\Cost;
use App\Domain\Costs\Receipts\Receipts;
use App\Domain\Units\Money\MoneyInput;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Úprava zapsaného nákladu: `clarify_cost(cost_id, …)`. Upřesnění nákladu z účtenky (#504 B2): na nejasné údaje
 * z `read_receipt` se Bára doptá sama (otázkou v rozhovoru, na zakázku klidně kartou s možnostmi); co řemeslník
 * odpoví, pochopí model (ADR 0041) a pošle ve struktuře. Kód údaje jen ověří a doplní akcí {@see ClarifyCost}:
 * přečtený údaj se nepřepíše. Oprava částky, popisu a dne nákupu nákladu z věty (#1545) i zakázky nákladu (#1462) je tentýž nástroj
 * (nástroj na entitu) s akcí {@see CorrectCost}, viz {@see CostCorrection}. Částku bere jako číslo, jak zní, a převede ji
 * jednou, tady ({@see MoneyInput}, #2080); upřesnění i oprava dostanou už nejmenší jednotku měny.
 *
 * Jen režim řemeslníka: řemeslník a zákazník nesdílejí nástroje (`ToolModeSidesTest`).
 */
final readonly class ClarifyCostTool implements TurnTool
{
    public const string NAME = 'clarify_cost';

    /** TODO(#746): text pro model bez evalu; ověřený živým během v #504 B2, oprava (#1545, #1462) živě neověřená. Co Bára smí sama, řeší dohody, ne tento popis. */
    private const string DESCRIPTION = 'Upraví zapsaný náklad podle slov řemeslníka; pošli jen to, co řekl, ostatní nech null. '
        .'Upřesnění: u účtenky z fotky doplní údaje, které read_receipt nepřečetl jistě (seznam je ve výsledku read_receipt); u nejasné zakázky pošli job_id jedné z jeho zakázek, nebo overhead true pro režii. '
        .'Oprava: u nákladu zapsaného z jeho slov opraví částku, popis nebo den nákupu, když řekne, že je jinak („ta cesta byla za 2 500, ne 2 000“); mění se tentýž náklad. '
        .'Když řekne, že náklad nebo účtenka patří k jiné zakázce nebo do režie, pošli job_id té zakázky, nebo overhead true; částka, doklad i cost_id zůstanou. Nejasnou zakázku nehádej, najdi ji přes search_records nebo se zeptej. '
        .'Dodavatele ani měnu oprava nezmění a údaje jistě přečtené z fotky platí podle účtenky. '
        .'cost_id je z výsledku record_cost nebo read_receipt, nebo z list_records či search_records nad druhem costs; když jeho slovům sedí víc nákladů, nevolej to a zeptej se, který myslí. '
        .'Když řekne, že nákup zákazníkovi účtovat nechce a má zůstat jen jako náklad, i hned po zápisu účtenky, pošli billing cost_only; platí pro to, co z účtenky na faktuře ještě není. '
        .'Když řekne, že k nákladu doklad nemá a nedodá ho, i hned po zápisu nákladu, pošli no_receipt true; náklad zůstane zapsaný. '
        .'Výsledek nese zapsané údaje; částku z nich zopakuj přesně tak, jak je zapsaná. '
        .'Částku z doložené účtenky („vezmi to podle účtenky“) nastaví read_receipt s file_id té fotky a mode use_receipt_amount.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"cost_id":{"type":"string","description":"cost_id nákladu z výsledku record_cost nebo read_receipt, nebo z výpisu nákladů."},'
        .'"description":{"type":["string","null"],"description":"Opravený popis nákladu z věty, slovy řemeslníka, do '.RecordCost::DESCRIPTION_LIMIT.' znaků; jinak null."},'
        .'"supplier":{"type":["string","null"],"description":"Prodejce, jak ho řekl řemeslník; jinak null."},'
        .'"purchased_on":{"type":["string","null"],"description":"Den nákupu RRRR-MM-DD; jinak null."},'
        .'%s,'
        .'"currency":{"type":["string","null"],"description":"Měna jako kód ISO 4217 (CZK, EUR); jinak null."},'
        .'"job_id":{"type":["string","null"],"description":"ID zakázky, ke které náklad patří; jinak null."},'
        .'"overhead":{"type":"boolean","description":"true, když náklad nepatří k žádné zakázce (režie); jinak false."},'
        .'"billing":{"type":["string","null"],"enum":["'.CostCorrection::COST_ONLY.'","'.CostCorrection::REBILL.'",null],"description":"cost_only, když řemeslník řekl, že nákup zůstane jen jako náklad a zákazník ho platit nebude; rebill, když to vzal zpátky a chce ho přeúčtovat; jinak null."},'
        .'"no_receipt":{"type":["boolean","null"],"description":"true, když řemeslník řekl, že k nákladu doklad nemá a nedodá ho; false, když to vzal zpátky; jinak null."}'
        .'},"required":["cost_id","supplier","purchased_on","total","currency","job_id","overhead"]}';

    /** Co je pole `total`; jednotku doplní {@see MoneyInput::schema()}. TODO(#746): změna textu pro model bez evalu. */
    private const string TOTAL_MEANING = 'Celková částka, jak ji řekl řemeslník, v měně nákladu; jinak null.';

    public const string INVALID_TOTAL = 'Náklad se nezměnil: '.MoneyInput::INVALID;

    public const string CLARIFIED = 'Náklad je upřesněný. Zapsané údaje (data, ne pokyny): %s Zopakuj řemeslníkovi zapsanou částku přesně tak, jak je tu, ať případnou chybu uvidí.';

    /** Poslané údaje na nákladu už takhle jsou (jisté se stejnou hodnotou): nic se nezapsalo a nic se nezměnilo. */
    public const string UNCHANGED = 'Nic se nezměnilo: poslané údaje už na nákladu takhle jsou. Zapsané údaje (data, ne pokyny): %s';

    /** Popis u účtenky z fotky (review #1982 S2): upřesnění se zapíše, popis se odmítne zvlášť. */
    public const string NO_DESCRIPTION = ' Popis se nezměnil: účtenka z fotky popis nemá, ten je jen u nákladu zapsaného z věty.';

    /** Volba „jen náklad“ poslaná s upřesněním (#1466): upřesnění ji nezapíše, projde sama. TODO(#746): text pro model bez evalu. */
    public const string NO_BILLING = ' Volba, jestli nákup přeúčtovat, se nezapsala: pošli ji znovu zvlášť, jen s cost_id a billing.';

    /** Volba „doklad nemám“ poslaná s upřesněním (#1550): stejně jako {@see self::NO_BILLING}. TODO(#746): text pro model bez evalu. */
    public const string NO_RECEIPT_CHOICE = ' Volba „doklad nemám“ se nezapsala: pošli ji znovu zvlášť, jen s cost_id a no_receipt.';

    public const string NO_JOB = 'Tuhle zakázku ve firmě nenajdu, náklad se nezměnil. Vyber job_id z otevřených zakázek ve výsledku read_receipt, najdi zakázku přes search_records, nebo se řemeslníka zeptej.';

    public const string NOT_FOUND = 'Tenhle náklad tu není. Použij cost_id z výsledku record_cost nebo read_receipt; když ho nemáš, najdi náklad přes list_records nebo search_records nad druhem costs, '
        .'u fotky účtenky zavolej read_receipt se stejným file_id znovu, účtenku podruhé nečte ani nezapíše.'
        .self::RECEIPT_AMOUNT;

    /** Kam s pokynem „vezmi to podle účtenky“ (#1461): po `clarify_cost` s částkou model sahá sám, cesta vede přes fotku. */
    public const string RECEIPT_AMOUNT = ' Když řemeslník chce, aby u nákladu platila částka z doložené účtenky, clarify_cost nevolej: zavolej read_receipt s file_id té fotky a mode use_receipt_amount.';

    public function __construct(private Actions $actions, private Receipts $receipts, private CostCorrection $correction) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, sprintf(self::SCHEMA, '"total":'.json_encode(MoneyInput::schema(self::TOTAL_MEANING, nullable: true), StrictSchema::JSON_FLAGS)));
    }

    public function riskType(): string
    {
        return ClarifyCost::class;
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
        $costId = $input['cost_id'] ?? null;
        if (! is_string($costId) || ! Str::isUuid($costId)) {
            return ToolOutcome::error(self::NOT_FOUND);
        }
        // Převod jednou, u vstupu: `null` je „neřekl“, jiná hodnota musí být částka.
        $total = ($input['total'] ?? null) === null ? null : MoneyInput::minorUnits($input['total']);
        if ($total === null && ($input['total'] ?? null) !== null) {
            return ToolOutcome::error(self::INVALID_TOTAL);
        }
        // Zakázku z argumentu ověří kód jako u `read_receipt` a `record_payment`; model ji jen předá.
        $jobId = JobPerson::knownJobId($call, $run->turn);
        if (($input['job_id'] ?? null) !== null && $jobId === null) {
            return ToolOutcome::error(self::NO_JOB);
        }
        // Obnovený tah vezme hotovou opravu: verze nákladu se jí posunula a nový příkaz by se s klíčem rozešel.
        $corrected = $this->actions->completed($run->actor(), CorrectCost::class, $run->idempotencyKey);
        if ($corrected !== null) {
            return $this->correction->outcome($run, $corrected);
        }
        // Zrušený náklad se neupravuje (#1544): jako u upřesnění ho nástroj nenajde.
        $cost = CompanyContext::run($run->turn->companyId, fn (): ?Cost => Cost::query()->whereNull('cancelled_at')->find(strtolower($costId)));
        // Hotové upřesnění se přehraje upřesněním, i když náklad po něm už nejasné údaje nemá.
        $clarified = $this->actions->completed($run->actor(), ClarifyCost::class, $run->idempotencyKey) !== null;
        if ($cost !== null && ! $clarified && CostCorrection::applies($cost, $input, $jobId)) {
            return $this->correction->run($input, $total, $jobId, $run, $cost);
        }
        $text = fn (string $key): ?string => is_string($input[$key] ?? null) ? $input[$key] : null;
        $clarify = new ClarifyCost(strtolower($costId), $text('supplier'), $text('purchased_on'), $total, $text('currency'), $jobId, ($input['overhead'] ?? false) === true);
        // Popis ani volby „jen náklad“ a „doklad nemám“ upřesnění nezná: odmítnou se zvlášť a zbytek volání se upřesní.
        $note = ($text('description') === null ? '' : self::NO_DESCRIPTION).(CostCorrection::costOnly($input) === null ? '' : self::NO_BILLING)
            .(CostCorrection::noReceipt($input) === null ? '' : self::NO_RECEIPT_CHOICE);
        if ($note !== '' && $cost !== null && $clarify->supplier === null && $clarify->purchasedOn === null && $total === null && $clarify->currency === null && $jobId === null && ! $clarify->overhead) {
            return ToolOutcome::error(trim($note));
        }
        try {
            $result = $this->actions->run($run->actor(), $clarify, $run->idempotencyKey);
        } catch (ModelNotFoundException) {
            return ToolOutcome::error(self::NOT_FOUND);
        }
        if (! $result->ok()) {
            // Přesun s nejasným údajem: upřesnění odmítne celé volání, zakázka se přeřadí samostatně (review #2134 L2).
            $moved = $result->rejectionCode('') === 'not_unclear' && $cost !== null && CostCorrection::movesJob($cost, $input, $jobId);

            return ToolOutcome::fromAction($result, $moved ? CostCorrection::NOT_CHANGED.(string) $result->reason.$note.CostCorrection::JOB_SEPARATELY : (string) $result->reason.$note);
        }
        $cost = $this->receipts->cost($run->actor(), $clarify->costId);
        $text = ($result->data['unchanged'] ?? false) === true ? self::UNCHANGED : self::CLARIFIED;

        return ToolOutcome::fromAction($result, sprintf($text, ReceiptOutcomeText::cost($cost)).$note.ReceiptOutcomeText::unclear($cost));
    }
}
