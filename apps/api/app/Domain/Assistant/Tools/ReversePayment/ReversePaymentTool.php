<?php

namespace App\Domain\Assistant\Tools\ReversePayment;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ReversePayment\ReversePaymentCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Types\CommandCall;
use App\Support\Tenancy\CompanyContext;

/**
 * Řemeslník chce platbu vzít zpět („to nezaplatil, spletl jsem se“): `reverse_payment(job_id, document_number,
 * payment_id)` (#52 část C). Storno je vždy na kartě (zakladatel 23. 11. 2026, {@see ReversePayment} nese
 * `AlwaysConfirm`), takže nástroj jen vybere platbu ({@see ReversalTarget}) a společnou kostrou {@see CommandCards}
 * založí kartu s odloženým příkazem {@see ReversePaymentCommand}. Třída nástroje je proto zápis bez dopadu ven
 * (`RaiseProposal`, jako `propose_billing_details`). V jednom rozhovoru čeká na tutéž platbu jedna karta (totéž =
 * `payment_id`); karty v rozhovorech různých uživatelů firmy rozhodne doména: druhé schválené storno odmítne
 * `payment_already_reversed`. Jen v režimu řemeslník.
 */
final readonly class ReversePaymentTool implements TurnTool
{
    public const string NAME = 'reverse_payment';

    private const string FAILED = 'Storno nešlo navrhnout';

    /**
     * Text karty, který skládá kód z platby, i ve výsledku pro model (review #1680 S1, rozhodnutí orchestrátora): Bára
     * zopakuje částku a datum platby, kterou opravdu poslala, ne slovo řemeslníka. Vzor `AMOUNT` u dobropisu.
     *
     * TODO(#746): změna textu pro model bez evalu.
     * TODO(#1685): přejde na společnou cestu, kdy výsledek nástroje za bránou nese text karty.
     */
    public const string ON_CARD = 'Na kartě stojí: „%s“ Řekni řemeslníkovi částku a datum platby tak, jak jsou na kartě.';

    /** Nová karta nahradí čekající kartu storna téže platby. */
    private const array REPLACING = ['payment_id'];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne storno zapsané platby, když řemeslník řekne, že platba nebyla (spletl se, zákazník nezaplatil, platba se vrátila). '
        .'Platba se nesmaže, označí se jako stornovaná a doklad bude znovu k úhradě. Storno vždy potvrdí řemeslník na kartě, tak mu řekni, že ji má ke schválení. '
        .'Platby zakázky najde nástroj sám; když jich je víc, vrátí je a ty se zeptej, kterou myslí.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"job_id":{"type":"string","description":"ID zakázky, ke které platba patří (z výsledku hledání nebo kontextu)."},'
        .'"document_number":{"type":["string","null"],"maxLength":20,"description":"Číslo dokladu, ke kterému platba patří, když ho řemeslník řekl; jinak null."},'
        .'"payment_id":{"type":["string","null"],"maxLength":64,"description":"ID platby z dřívějšího výpisu plateb tohoto nástroje; jinak null."}'
        .'},"required":["job_id","document_number","payment_id"]}';

    public function __construct(private CommandCards $cards, private ReversePaymentCommand $command) {}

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
        return RaiseProposal::class;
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

    /**
     * Karta storna vybrané platby s jejím textem ve výsledku, nebo rada modelu (kterou platbu, žádná není). Text je
     * tentýž, jaký skládá příkaz pro kartu; obnovený tah ho vezme z karty, kterou volání už založilo.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $card = null;
        $outcome = $this->cards->raise($call, $run, function () use ($call, $run, &$card): Deferral|ToolOutcome {
            $paymentId = ReversalTarget::payment($call, $run);
            if ($paymentId instanceof ToolOutcome) {
                return $paymentId;
            }
            $input = ['payment_id' => $paymentId];
            $card = (string) $this->command->text($input);

            return new Deferral(app(TurnSubjects::class)->proposalSubjectOf($run->turn), $card, new CommandCall(ReversePaymentCommand::NAME, $input));
        }, self::FAILED, self::REPLACING);
        $card ??= $outcome->proposalId === null ? null : CompanyContext::run($run->turn->companyId, fn (): mixed => data_get(Proposal::query()->find($outcome->proposalId)?->payload, 'text'));

        return $outcome->isError || ! is_string($card) || $card === '' ? $outcome : $outcome->saying($outcome->text.' '.sprintf(self::ON_CARD, $card));
    }
}
