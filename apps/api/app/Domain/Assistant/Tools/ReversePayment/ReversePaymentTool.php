<?php

namespace App\Domain\Assistant\Tools\ReversePayment;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\JobPerson;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Proposals\Commands\ReversePayment\ReversePaymentCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Řemeslník chce platbu vzít zpět („to nezaplatil, spletl jsem se“): `reverse_payment(job_id, document_number,
 * payment_id)` (#52 část C). Storno je vždy na kartě ({@see ReversePayment} nese `AlwaysConfirm`), takže nástroj jen
 * vybere platbu ({@see ReversalTarget}) a navrhne kartu {@see ReversePaymentCommand}. Jen v režimu řemeslník
 * a jen pro vlastníka.
 */
final readonly class ReversePaymentTool implements TurnTool
{
    public const string NAME = 'reverse_payment';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne storno zapsané platby, když řemeslník řekne, že platba nebyla (spletl se, zákazník nezaplatil, platba se vrátila). '
        .'Platba se nesmaže, označí se jako stornovaná a doklad bude znovu k úhradě. Storno vždy potvrdí řemeslník na kartě. '
        .'Platby zakázky najde nástroj sám; když jich je víc, vrátí je a ty se zeptej, kterou myslí.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"job_id":{"type":"string","description":"ID zakázky, ke které platba patří (z výsledku hledání nebo kontextu)."},'
        .'"document_number":{"type":["string","null"],"maxLength":20,"description":"Číslo dokladu, ke kterému platba patří, když ho řemeslník řekl; jinak null."},'
        .'"payment_id":{"type":["string","null"],"maxLength":64,"description":"ID platby z dřívějšího výpisu plateb tohoto nástroje; jinak null."}'
        .'},"required":["job_id","document_number","payment_id"]}';

    public function __construct(private ReversePaymentCommand $command) {}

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
        return ReversePayment::class;
    }

    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return JobPerson::ofJob($call, $turn);
    }

    public function modes(): array
    {
        return [AssistantMode::Tradesman];
    }

    /** Karta storna; druhou kartu storna téže platby nezaloží. */
    public function defer(ToolCall $call, ToolRun $run): Deferral|ToolOutcome
    {
        return CompanyContext::run($run->turn->companyId, function () use ($call, $run): Deferral|ToolOutcome {
            $paymentId = ReversalTarget::payment($call, $run);
            if ($paymentId instanceof ToolOutcome) {
                return $paymentId;
            }
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            if (ReversalTarget::proposed($paymentId, $subject)) {
                return new ToolOutcome(ProposeDecision::PENDING);
            }
            $input = ['payment_id' => $paymentId];

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(ReversePaymentCommand::NAME, $input));
        });
    }

    /**
     * Storno parťák nikdy neprovede sám: třída `AlwaysConfirm` vede bránu vždy na kartu ({@see defer()}).
     *
     * @throws LogicException kdyby brána storno pustila bez karty
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        throw new LogicException('Storno platby jde jen přes kartu (AlwaysConfirm).');
    }
}
