<?php

namespace App\Domain\Assistant\Tools\ProposeCreditNote;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Company\Company;
use App\Domain\Documents\Actions\CreateDocumentDraft;
use App\Domain\Documents\CreditNotes\Corrections;
use App\Domain\Documents\CreditNotes\CreditNoteContent;
use App\Domain\Documents\Document;
use App\Domain\Documents\Issuance\PaymentTerms;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Documents\Totals\TaxNote;
use App\Domain\Documents\Types\CreditNote\CreditNoteType;
use App\Domain\Proposals\Commands\IssueCreditNote\IssueCreditNoteCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;

/**
 * Dobropis z věty řemeslníka `propose_credit_note` (#54, B2): „U Svobody jsem účtoval o hodinu víc.“ Kterou položku
 * a o kolik, pozná model z výpisu položek faktury (ADR 0041); kód najde fakturu zakázky, nebo zákazníka i bez
 * zakázky ({@see CreditNoteTarget}, #1904), spočítá částku dobropisu ({@see CreditNoteContent}) a založí kartu {@see IssueCreditNoteCommand}, kterou řemeslník
 * schválí podpisem. Dobropis se vystaví až po souhlasu, nikdy rovnou. Faktura v konceptu se opravuje přímo.
 *
 * Třída nástroje je založení konceptu dobropisu (`CreateDocumentDraft`, volné za uživatele): koncept nic neposílá
 * a karta potřebuje jeho ID a verzi, které podpis váže. Existující koncept k faktuře nástroj použije znovu.
 * Jen v režimu řemeslník; vlastníka od člena nástroj nerozlišuje (zakladatel v #54).
 *
 * @phpstan-import-type Correction from CreditNoteContent
 */
final readonly class ProposeCreditNoteTool implements TurnTool
{
    public const string NAME = 'propose_credit_note';

    private const string FAILED = 'Návrh dobropisu nešel založit';

    /** Nová karta nahradí čekající kartu téhož konceptu dobropisu. */
    private const array REPLACING = ['document_id'];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne dobropis k vystavené faktuře (u zakázky, nebo na zákazníka bez zakázky), když řemeslník řekl, že na ní účtoval víc, než měl (o hodinu víc, sleva z položky, vrácený materiál). '
        .'Položky faktury ti vypíše volání s corrections null; když jejich výpis od tohoto nástroje už máš, pošli rovnou opravy podle toho, co řekl řemeslník; nic nedopočítávej a nedomýšlej. '
        .'Když z jeho věty nepoznáš položku nebo o kolik, zeptej se ho a nic neposílej. '
        .'Čeká-li k faktuře karta dobropisu, nová ji nahradí: pošli všechny opravy, které mají platit, v jednom volání. '
        .'Důvod opravy napiš jeho slovy, patří na doklad. Dobropis se nevystaví hned, až po jeho souhlasu. '.CardAnswerHints::IN_PHONE_SIGNED.' '
        .'Částku dobropisu ti vrátí nástroj; řekni ji tak, jak je, sama ji nepočítej. Po souhlasu odejde zákazníkovi odkaz na dobropis, pokud mu jde psát; kudy, ti řekne nástroj.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string AMOUNT = 'Dobropis na kartě je na %s%s; tuhle částku řekni řemeslníkovi tak, jak je.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string REPLACED = ' Nahrazená karta měla i opravy, které v nové nejsou: %s. Jestli mají platit i ty, pošli propose_credit_note znovu se všemi opravami najednou.';

    public function __construct(private CommandCards $cards, private Actions $actions, private IssueCreditNoteCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        // Pole částky skládá {@see SaidCorrections::amountFields()} za běhu, proto schéma není konstanta.
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{'
            .'"job_id":{"type":["string","null"],"description":"ID zakázky, jejíž fakturu dobropis opravuje (z výsledku hledání nebo kontextu); null, když faktura zakázku nemá."},'
            .'"person_id":{"type":["string","null"],"description":"ID nebo adresa zákazníka (people/…) z výsledku hledání, když job_id je null; nástroj projde všechny jeho faktury. Jinak null."},'
            .'"document_number":{"type":["string","null"],"maxLength":20,"description":"Číslo faktury, když je vystavených faktur víc; jinak null."},'
            .'"corrections":{"type":["array","null"],"description":"Opravené položky faktury; null = vypiš mi položky faktury.","items":{"type":"object","properties":{'
            .'"line":{"type":"integer","minimum":1,"description":"Číslo položky z výpisu faktury."},'
            .'"quantity":{"type":["string","null"],"description":"O kolik jednotek položky méně, jako text (\"1\", \"0.5\"); jinak null."},'
            .SaidCorrections::amountFields()
            .'},"required":["line","quantity","amount","amount_vat"],"additionalProperties":false}},'
            .'"reason":{"type":"string","maxLength":1000,"description":"Důvod opravy slovy řemeslníka, třeba „Účtováno o hodinu víc.“"}'
            .'},"required":["job_id","document_number","corrections","reason"]}');
    }

    public function riskType(): string
    {
        return CreateDocumentDraft::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobDocumentChoice::customer($call, $turn);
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
     * Výpis položek, nebo karta dobropisu s částkou spočítanou kódem; jinak proč nevznikla. Obnovený tah se nejdřív
     * zeptá, jestli karta už vznikla. Koncept dobropisu založí jen jednou (klíč z volání) a čeká-li na něj už karta,
     * nová ji nahradí ({@see CommandCards}, totéž = `document_id`); model se dozví opravy nahrazené karty.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $company = $run->turn->companyId;
        $invoice = CompanyContext::run($company, fn () => CreditNoteTarget::invoice($call, $run->turn));
        if ($invoice instanceof ToolOutcome) {
            return $invoice;
        }
        $currency = CompanyContext::run($company, fn () => IssuedPayment::of($invoice)->currency);
        $restored = $this->cards->raised($run, self::FAILED);
        if ($restored !== null) {
            $amount = CompanyContext::run($company, fn () => self::restoredAmount($invoice, $restored, $currency));

            return $amount === null ? $restored : $restored->saying($restored->text.' '.$amount);
        }
        $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
        $waiting = CompanyContext::run($company, fn () => CreditNoteTarget::waiting($invoice, $subject));
        $corrections = $call->input['corrections'] ?? null;
        if ($corrections === null || $corrections === []) {
            return CompanyContext::run($company, fn () => InvoiceLines::listing($invoice, $waiting));
        }
        // Opravy a částka napřed: neproveditelný dobropis koncept nezaloží.
        $corrections = SaidCorrections::toMinorUnits($corrections);
        if ($corrections instanceof ToolOutcome) {
            return $corrections;
        }
        $credit = CompanyContext::run($company, fn () => InvoiceLines::exhausted($invoice) ?? self::credit($invoice, $corrections, $call->input['reason'] ?? null));
        if ($credit instanceof ToolOutcome) {
            return $credit;
        }
        $draft = $this->draft($invoice, $run);
        if ($draft instanceof ToolOutcome) {
            return $draft;
        }
        $sending = CompanyContext::run($company, fn () => CreditNoteSending::input($invoice));
        $outcome = $this->cards->raise($call, $run, function () use ($subject, $draft, $credit, $sending): Deferral|ToolOutcome {
            $input = ['document_id' => $draft->id, 'expected_version' => $draft->version, ...array_diff_key($credit, ['tax' => 1]), ...$sending];
            try {
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(CreditNoteTarget::NOT_PROPOSED.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(IssueCreditNoteCommand::NAME, $input));
        }, self::FAILED, self::REPLACING);
        if ($outcome->isError) {
            return $outcome;
        }
        $said = CompanyContext::run($company, fn () => CreditNoteSending::said($invoice, $sending));
        $missing = self::missing($waiting, $credit['corrections']);
        $note = $missing === [] ? '' : sprintf(self::REPLACED, CompanyContext::run($company, fn () => InvoiceLines::spoken($invoice, $missing)));

        return $outcome->saying($outcome->text.' '.sprintf(self::AMOUNT, SpokenAmount::of($credit['payable'], $currency), $credit['tax']).$said.$note);
    }

    /**
     * Opravy, částka dobropisu spočítaná z faktury, důvod a výchozí lhůta; jinak proč dobropis nejde.
     *
     * @return array{corrections: list<Correction>, payable: int, reason: string, due_days: int, tax: string}|ToolOutcome
     */
    private static function credit(Document $invoice, mixed $corrections, mixed $reason): array|ToolOutcome
    {
        $reason = is_string($reason) ? $reason : '';
        try {
            $corrections = Corrections::from($corrections, 'invalid_correction');
            $content = CreditNoteContent::of($invoice, $corrections, $reason, PaymentTerms::DEFAULT_DUE_DAYS, Company::current()->today());
        } catch (Rejection $rejection) {
            return ToolOutcome::error(CreditNoteTarget::NOT_PROPOSED.$rejection->getMessage().InvoiceLines::discountRows($invoice));
        }

        return ['corrections' => $corrections, 'payable' => $content->totals->payable, 'reason' => $reason, 'due_days' => PaymentTerms::DEFAULT_DUE_DAYS, 'tax' => TaxNote::of($content->totals->toArray()) ?? ''];
    }

    /**
     * Opravy čekajících karet, které nové opravy neobsahují: táž položka a totéž množství (`bccomp`), nebo táž částka.
     * Jen ty Bára dostane jako opravy nahrazené karty (review #1441 kolo 2 S1). Zůstává i s pamětí nástrojů (#1665):
     * karta může být starší než okno paměti, a bez věty by její opravy tiše zmizely.
     *
     * @param  list<list<Correction>>  $waiting
     * @param  list<Correction>  $new
     * @return list<Correction>
     */
    private static function missing(array $waiting, array $new): array
    {
        $missing = [];
        foreach (array_merge([], ...$waiting) as $old) {
            $kept = array_filter($new, fn (array $correction): bool => $correction['line'] === $old['line'] && self::sameChange($correction, $old));
            if ($kept === [] && ! in_array($old, $missing, true)) {
                $missing[] = $old;
            }
        }

        return $missing;
    }

    /**
     * Mění obě opravy položku stejně?
     *
     * @param  Correction  $a
     * @param  Correction  $b
     */
    private static function sameChange(array $a, array $b): bool
    {
        if ($a['quantity'] === null || $b['quantity'] === null) {
            return $a['quantity'] === $b['quantity'] && $a['amount'] === $b['amount'] && ($a['amount_vat'] ?? null) === ($b['amount_vat'] ?? null);
        }

        return is_numeric($a['quantity']) && is_numeric($b['quantity']) && bccomp($a['quantity'], $b['quantity'], 3) === 0;
    }

    /**
     * Částka karty, kterou založil obnovený tah, i s daní jako na hlavní cestě: u vystaveného dobropisu z jeho součtů,
     * jinak spočítaná ze vstupu karty; `null`, když ji říct nejde. Kudy dobropis po souhlasu odejde, řekne jen karta,
     * která ještě čeká: u vystaveného by věta „dokud neschválí, neříkej, že odešel“ neplatila (review #1942 L3).
     */
    private static function restoredAmount(Document $invoice, ToolOutcome $restored, string $currency): ?string
    {
        $card = data_get(Proposal::query()->find($restored->proposalId)?->payload, 'command.input');
        $payable = is_array($card) ? ($card['payable'] ?? null) : null;
        if (! is_array($card) || ! is_int($payable)) {
            return null;
        }
        $id = $card['document_id'] ?? null;
        $draft = is_string($id) ? Document::query()->find($id) : null;
        if ($draft instanceof Document && $draft->state === Document::ISSUED) {
            return sprintf(self::AMOUNT, SpokenAmount::of($payable, $currency), TaxNote::of(is_array($draft->totals) ? $draft->totals : []) ?? '');
        }
        $credit = self::credit($invoice, $card['corrections'] ?? null, $card['reason'] ?? null);

        return sprintf(self::AMOUNT, SpokenAmount::of($payable, $currency), is_array($credit) ? $credit['tax'] : '').CreditNoteSending::said($invoice, $card);
    }

    /** Koncept dobropisu k faktuře: existující, nebo nově založený (klíč z volání, takže obnovený tah nezaloží druhý). */
    private function draft(Document $invoice, ToolRun $run): Document|ToolOutcome
    {
        $existing = CompanyContext::run($run->turn->companyId, fn () => CreditNoteTarget::draft($invoice));
        if ($existing !== null) {
            return $existing;
        }
        // Dobropis patří tam, kam jeho faktura: zakázce, nebo bez ní témuž člověku (#1885).
        $draft = new CreateDocumentDraft($invoice->job_id, CreditNoteType::NAME, $invoice->id, $invoice->person_id);
        $created = $this->actions->run($run->actor(), $draft, "{$run->idempotencyKey}:draft");
        $id = $created->data['document_id'] ?? null;
        if (! $created->ok() || ! is_string($id)) {
            return ToolOutcome::fromAction($created, CreditNoteTarget::NOT_PROPOSED.(string) $created->reason);
        }

        return CompanyContext::run($run->turn->companyId, fn () => Document::query()->findOrFail($id));
    }
}
