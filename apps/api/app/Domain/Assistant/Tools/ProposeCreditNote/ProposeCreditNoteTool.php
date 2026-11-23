<?php

namespace App\Domain\Assistant\Tools\ProposeCreditNote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\CreditNotes\Corrections;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;

/**
 * Dobropis z věty řemeslníka `propose_credit_note` (#54, B2): „U Svobody jsem účtoval o hodinu víc.“ Kterou položku
 * a o kolik, pozná model z výpisu položek faktury (ADR 0041); kód najde fakturu zakázky ({@see CreditNoteTarget}),
 * spočítá částku dobropisu ({@see CreditNoteContent}) a založí kartu {@see IssueCreditNoteCommand}, kterou řemeslník
 * schválí podpisem. Dobropis se vystaví až po souhlasu, nikdy rovnou. Faktura v konceptu se opravuje přímo.
 *
 * Třída nástroje je založení konceptu dobropisu (`CreateDocumentDraft`, volné za uživatele): koncept nic neposílá
 * a karta potřebuje jeho ID a verzi, které podpis váže. Existující koncept k faktuře nástroj použije znovu.
 * Jen v režimu řemeslník; vlastníka od člena nástroj nerozlišuje (zakladatel v #54).
 */
final readonly class ProposeCreditNoteTool implements TurnTool
{
    public const string NAME = 'propose_credit_note';

    private const string FAILED = 'Návrh dobropisu nešel založit';

    /** Nová karta nahradí čekající kartu téhož konceptu dobropisu. */
    private const array REPLACING = ['document_id'];

    /** TODO(#746): změna textu pro model bez evalu. TODO(#277): s odesláním dokladů vypustit větu, že dobropis zákazníkovi neodchází. */
    private const string DESCRIPTION = 'Navrhne dobropis k vystavené faktuře zakázky, když řemeslník řekl, že na ní účtoval víc, než měl (o hodinu víc, sleva z položky, vrácený materiál). '
        .'Nejdřív pošli corrections null: nástroj ti vypíše položky faktury. Pak pošli opravy podle toho, co řekl řemeslník; nic nedopočítávej a nedomýšlej. '
        .'Důvod opravy napiš jeho slovy, patří na doklad. Dobropis se nevystaví hned: řemeslník ho potvrdí na kartě. Zákazníkovi dobropis sám neodchází.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"job_id":{"type":"string","description":"ID zakázky, jejíž fakturu dobropis opravuje (z výsledku hledání nebo kontextu)."},'
        .'"document_number":{"type":["string","null"],"maxLength":20,"description":"Číslo faktury, když má zakázka víc vystavených faktur; jinak null."},'
        .'"corrections":{"type":["array","null"],"description":"Opravené položky faktury; null = vypiš mi položky faktury.","items":{"type":"object","properties":{'
        .'"line":{"type":"integer","minimum":1,"description":"Číslo položky z výpisu faktury."},'
        .'"quantity":{"type":["string","null"],"description":"O kolik jednotek položky méně, jako text (\"1\", \"0.5\"); jinak null."},'
        .'"amount":{"type":["integer","null"],"minimum":1,"description":"Sleva z položky v haléřích (100 Kč = 10000); jinak null."}'
        .'},"required":["line","quantity","amount"],"additionalProperties":false}},'
        .'"reason":{"type":"string","maxLength":1000,"description":"Důvod opravy slovy řemeslníka, třeba „Účtováno o hodinu víc.“"}'
        .'},"required":["job_id","document_number","corrections","reason"]}';

    public function __construct(private CommandCards $cards, private Actions $actions, private IssueCreditNoteCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, self::SCHEMA);
    }

    public function riskType(): string
    {
        return CreateDocumentDraft::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::ofJob($call, $turn);
    }

    public function defer(ToolCall $call, ToolRun $run): ?Deferral
    {
        return null;
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    /**
     * Výpis položek, nebo karta dobropisu; jinak proč nevznikla. Koncept dobropisu založí jen jednou (klíč z volání)
     * a čeká-li na něj už karta, nová ji nahradí ({@see CommandCards}, totéž = `document_id`).
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $invoice = CompanyContext::run($run->turn->companyId, fn () => CreditNoteTarget::invoice($call));
        if ($invoice instanceof ToolOutcome) {
            return $invoice;
        }
        $corrections = $call->input['corrections'] ?? null;
        if ($corrections === null || $corrections === []) {
            return CompanyContext::run($run->turn->companyId, fn () => CreditNoteTarget::lines($invoice));
        }
        // Opravy a částka napřed: neproveditelný dobropis koncept nezaloží.
        $credit = CompanyContext::run($run->turn->companyId, fn () => self::credit($invoice, $corrections, $call->input['reason'] ?? null));
        if ($credit instanceof ToolOutcome) {
            return $credit;
        }
        $draft = $this->draft($invoice, $run);
        if ($draft instanceof ToolOutcome) {
            return $draft;
        }

        return $this->cards->raise($call, $run, function () use ($run, $draft, $credit): Deferral|ToolOutcome {
            $input = ['document_id' => $draft->id, 'expected_version' => $draft->version, ...$credit];
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            try {
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(CreditNoteTarget::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(IssueCreditNoteCommand::NAME, $input));
        }, self::FAILED, self::REPLACING);
    }

    /**
     * Opravy, částka dobropisu spočítaná z faktury, důvod a výchozí lhůta; jinak proč dobropis nejde.
     *
     * @return array{corrections: list<array{line: int, quantity: string|null, amount: int|null}>, payable: int, reason: string, due_days: int}|ToolOutcome
     */
    private static function credit(Document $invoice, mixed $corrections, mixed $reason): array|ToolOutcome
    {
        $reason = is_string($reason) ? $reason : '';
        try {
            $corrections = Corrections::from($corrections, 'invalid_correction');
            $content = CreditNoteContent::of($invoice, $corrections, $reason, PaymentTerms::DEFAULT_DUE_DAYS, Company::current()->today());
        } catch (Rejection $rejection) {
            return ToolOutcome::error(CreditNoteTarget::NOT_PROPOSED.$rejection->getMessage());
        }

        return ['corrections' => $corrections, 'payable' => $content->totals->payable, 'reason' => $reason, 'due_days' => PaymentTerms::DEFAULT_DUE_DAYS];
    }

    /** Koncept dobropisu k faktuře: existující, nebo nově založený (klíč z volání, takže obnovený tah nezaloží druhý). */
    private function draft(Document $invoice, ToolRun $run): Document|ToolOutcome
    {
        $existing = CompanyContext::run($run->turn->companyId, fn () => CreditNoteTarget::draft($invoice));
        if ($existing !== null) {
            return $existing;
        }
        $created = $this->actions->run($run->actor(), new CreateDocumentDraft($invoice->job_id, CreditNoteType::NAME, $invoice->id), "{$run->idempotencyKey}:draft");
        $id = $created->data['document_id'] ?? null;
        if (! $created->ok() || ! is_string($id)) {
            return ToolOutcome::fromAction($created, CreditNoteTarget::NOT_PROPOSED.(string) $created->reason);
        }

        return CompanyContext::run($run->turn->companyId, fn () => Document::query()->findOrFail($id));
    }
}
