<?php

namespace App\Domain\Assistant\Tools\RecordPayment;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardInResult\ShowsCardInResult;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobDocuments\JobDocumentChoice;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Documents\Actions\RecordManualPayment;
use App\Domain\Proposals\Commands\RecordPayment\RecordPaymentCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;

/**
 * Řemeslník řekl, že dostal zaplaceno: `record_payment(job_id, person_id, document_number, amount)` (#52 část B). Kdo a
 * kolik, pozná model (ADR 0041); kód najde doklad k úhradě zakázky, nebo zákazníka i bez zakázky (#1904,
 * {@see PaymentTarget}) a platbu navrhne kartou {@see RecordPaymentCommand}. Sama ji Bára nezapíše ani po dohodě: akce
 * {@see RecordManualPayment} je bez oblasti.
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

    public function __construct(private RecordPaymentCommand $command) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        // Pole částky skládá {@see PaymentTarget::amountField()} za běhu, proto schéma není konstanta.
        return new Tool(self::NAME, self::DESCRIPTION, '{"type":"object","properties":{'
            .PaymentTarget::JOB_FIELD.','.PaymentTarget::PERSON_FIELD.','.PaymentTarget::DOCUMENT_NUMBER_FIELD.','.PaymentTarget::amountField().','
            .'"another_instalment":{"type":"boolean","description":"true jen když řemeslník potvrdil, že jde o další splátku vedle platby, která už čeká na kartě; jinak false."}'
            .'},"required":["job_id","document_number","amount","another_instalment"]}');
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
            $pending = PendingPayments::refusal($payment, ($call->input['another_instalment'] ?? false) === true);
            if ($pending !== null) {
                return $pending;
            }

            return new Deferral($subject, (string) $this->command->text($payment), new CommandCall(RecordPaymentCommand::NAME, $payment));
        });
    }

    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return ToolOutcome::error(PaymentTarget::CARD_ONLY);
    }
}
