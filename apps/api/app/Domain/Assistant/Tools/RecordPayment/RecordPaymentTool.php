<?php

namespace App\Domain\Assistant\Tools\RecordPayment;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\CardInResult\ShowsCardInResult;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Documents\Document;
use App\Domain\Documents\Payment\IssuedPayment;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Řemeslník řekl, že dostal zaplaceno: `record_payment(job_id, person_id, document_number, amount)` (#52 část B). Kdo a
 * kolik, pozná model (ADR 0041); kód najde doklad k úhradě zakázky, nebo zákazníka i bez zakázky (#1904,
 * {@see PaymentTarget}) a zapíše platbu akcí {@see RecordManualPayment}, nebo ji bez povolení oblasti peníze navrhne kartou {@see RecordPaymentCommand}.
 * Okamžik i klíč platby jsou ze zprávy řemeslníka, takže totéž řečené jednou se zapíše jednou.
 *
 * Rozhodnutí zakladatele 23. 11. 2026 (#52): platbu vyšší než zbytek Bára nezapíše a zeptá se zpět; platba vždy
 * patří k dokladu, bez něj Bára nabídne připravit fakturu nebo zálohovou fakturu. Jen v režimu řemeslník; finance
 * vidí jen vlastník: členovi nástroj nic z peněz neukáže ({@see PaymentTarget::input()}). Výsledek karty nese její
 * text ({@see ShowsCardInResult}, #1685): Bára řekne částku a doklad z karty, ne ze slova řemeslníka.
 */
final readonly class RecordPaymentTool implements ShowsCardInResult
{
    public const string NAME = 'record_payment';

    /** TODO(#746): změna textu pro model bez evalu; laděno podle živých běhů na Haiku (PR #1415 a B2). */
    private const string DESCRIPTION = 'Zapíše platbu, když ti řemeslník řekl, že od zákazníka dostal zaplaceno (celý doklad, nebo část). '
        .'Zavolej ho, jakmile znáš zakázku, nebo zákazníka, když doklad zakázku nemá: vystavený doklad k úhradě a kolik na něm zbývá najde nástroj sám, neptej se na ně předem. '
        .'Vystavené faktury a kolik na nich zbývá ukáže list_records s kind invoices. Když tam fakturu nevidíš, nesuď z toho, že není, a nástroj zavolej: řekne ti, proč platbu zapsat nejde. '
        .'Když řemeslník částku neřekl („Novák zaplatil“), pošli amount null, to je celý zbytek dokladu. '
        .'Platba vždy patří k vystavenému dokladu; částku ber jen z toho, co řekl řemeslník, nic nedopočítávej. '
        .'Platba se nezapíše hned, řemeslník ji vždy potvrdí na kartě.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"job_id":{"type":["string","null"],"description":"ID zakázky, ke které platba patří (z výsledku hledání nebo kontextu); null, když doklad zakázku nemá."},'
        .'"person_id":{"type":["string","null"],"description":"ID nebo adresa zákazníka (people/…) z výsledku hledání, když job_id je null; nástroj projde všechny jeho doklady. Jinak null."},'
        .'"document_number":{"type":["string","null"],"maxLength":20,"description":"Číslo dokladu, když je víc dokladů k úhradě; jinak null."},'
        .'"amount":{"type":["integer","null"],"minimum":1,"description":"Zaplacená částka v haléřích (1 000 Kč = 100000), jak ji řekl řemeslník. null = zaplatil celý zbytek dokladu."},'
        .'"another_instalment":{"type":"boolean","description":"true jen když řemeslník potvrdil, že jde o další splátku vedle platby, která už čeká na kartě; jinak false."}'
        .'},"required":["job_id","document_number","amount","another_instalment"]}';

    private const string RECORDED = 'Platba je zapsaná. %s';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string ALREADY_RECORDED = 'Tahle platba je z téže zprávy už zapsaná a řemeslník o ní zprávu má, nic dalšího se nezapsalo. %s';

    /** Zpráva řemeslníkovi u zápisu s povolením oblasti, složená z výsledku akce. */
    private const string NOTICE = 'Zapsala jsem bez ptaní (oblast peníze je povolená) platbu %s od %s k dokladu %s. %s';

    public function __construct(private RecordPaymentCommand $command) {}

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
        return RecordManualPayment::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobDocumentChoice::customer($call, $turn);
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    /** Karta platby z ověřeného vstupu; druhou kartu téže platby nezaloží ({@see PendingPayments}). */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        return CompanyContext::run($run->turn->companyId, function () use ($call, $run): Deferral|ToolOutcome {
            $payment = PaymentTarget::input($call, $run);
            if ($payment instanceof ToolOutcome) {
                return $payment;
            }
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $pending = PendingPayments::refusal($payment, $subject, ($call->input['another_instalment'] ?? false) === true);
            if ($pending !== null) {
                return $pending;
            }

            return new Deferral($subject, (string) $this->command->text($payment), new CommandCall(RecordPaymentCommand::NAME, $payment));
        });
    }

    /**
     * Zápis s povolením: klíč akce je ze zprávy, takže opakované volání z téže zprávy platbu nezdvojí. Čekající karta
     * platby k témuž dokladu z dřívější zprávy zápis zastaví stejně jako kartu ({@see PendingPayments}, review #1438
     * S2): jinak by se zapsala teď i po schválení staré karty.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $payment = CompanyContext::run($run->turn->companyId, function () use ($call, $run): array|ToolOutcome {
            $payment = PaymentTarget::input($call, $run);

            if ($payment instanceof ToolOutcome) {
                return $payment;
            }
            $pending = PendingPayments::refusal($payment, app(TurnSubjects::class)->proposalSubjectOf($run->turn), ($call->input['another_instalment'] ?? false) === true);

            // I „karta už čeká“ je tu nezapsáno: bez chyby by brána hlásila řemeslníkovi provedení.
            if ($pending === null) {
                return $payment;
            }
            $refused = new ToolOutcome($pending->text, isError: true);

            // Text čekající karty se v paměti nepřehraje, stejně jako na kartě ({@see CardInResult}).
            return $pending->replaysInputOnly ? $refused->inputOnly() : $refused;
        });
        if ($payment instanceof ToolOutcome) {
            return $payment;
        }
        $result = app(Actions::class)->run($run->actor(), new RecordManualPayment($payment['document_id'], $payment['amount'], $payment['told_at']), RecordPaymentCommand::key($payment));
        if (! $result->ok()) {
            return ToolOutcome::fromAction($result, PaymentTarget::refusal(new Rejection($result->rejectionCode('rejected'), (string) $result->reason, $result->data)));
        }

        $rest = PaymentTarget::recorded($result->data);
        $notice = self::notice($run, $payment['document_id'], $result->data, $rest);
        if ($result->replayed && self::told($run, $notice)) {
            // Jiné volání z téže zprávy platbu už zapsalo a řemeslníkovi to řeklo (review #1438 kolo 2 S1). Obnovené
            // volání, kterému zpráva po pádu chybí, ji dostane jako dřív.
            return new ToolOutcome(sprintf(self::ALREADY_RECORDED, $rest), isError: true, actionInvocationId: $result->invocationId);
        }

        return new ToolOutcome(sprintf(self::RECORDED, $rest), actionInvocationId: $result->invocationId, notice: $notice);
    }

    /** Dostal už řemeslník v tomto rozhovoru zprávu `$notice`? */
    private static function told(ToolRun $run, string $notice): bool
    {
        return CompanyContext::run($run->turn->companyId, function () use ($run, $notice): bool {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);

            return Proposal::query()->where('subject_type', $subject->type)->where('subject_id', $subject->id)
                ->where('type', NoticeType::NAME)->where('payload->text', $notice)->exists();
        });
    }

    /**
     * Zpráva řemeslníkovi o zápisu z výsledku akce, ne z karty: po zápisu doklad může být uhrazený a karta by už
     * nešla složit (živý běh #1438: celá platba s povolením shodila tah).
     *
     * @param  array<string, mixed>  $data
     */
    private static function notice(ToolRun $run, string $documentId, array $data, string $rest): string
    {
        return CompanyContext::run($run->turn->companyId, function () use ($documentId, $data, $rest): string {
            $document = Document::query()->findOrFail($documentId);
            $issued = IssuedPayment::of($document);
            $amount = DB::table('payments')->where('id', $data['payment_id'] ?? null)->value('amount');

            return sprintf(self::NOTICE, SpokenAmount::of(is_numeric($amount) ? (int) $amount : 0, $issued->currency), RecordPaymentCommand::customer($document), $issued->documentNumber, $rest);
        });
    }
}
