<?php

namespace App\Domain\Assistant\Tools\ReversePayment;

use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardAnswerHints\CardAnswerHints;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\Documents\Actions\ReversePayment;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\ReversePayment\ReversePaymentCommand;
use App\Domain\Proposals\Types\CommandCall;

/**
 * Řemeslník chce platbu vzít zpět („to nezaplatil, spletl jsem se“): `reverse_payment(job_id, person_id,
 * document_number, payment_id)` (#52 část C, doklad bez zakázky přes zákazníka #1904). Storno je vždy na kartě
 * (zakladatel 23. 11. 2026, {@see ReversePayment} nese `AlwaysConfirm`), takže nástroj jen vybere platbu ({@see ReversalTarget}) a společnou kostrou {@see CommandCards}
 * založí kartu s odloženým příkazem {@see ReversePaymentCommand}. Třída nástroje je proto zápis bez dopadu ven
 * (`RaiseProposal`, jako `propose_billing_details`). V jednom rozhovoru čeká na tutéž platbu jedna karta (totéž =
 * `payment_id`); karty v rozhovorech různých uživatelů firmy rozhodne doména: druhé schválené storno odmítne
 * `payment_already_reversed`. Jen v režimu řemeslník.
 */
final readonly class ReversePaymentTool implements TurnTool
{
    public const string NAME = 'reverse_payment';

    private const string FAILED = 'Storno nešlo navrhnout';

    /** Nová karta nahradí čekající kartu storna téže platby. */
    private const array REPLACING = ['payment_id'];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Navrhne storno zapsané platby, když řemeslník řekne, že platba nebyla (spletl se, zákazník nezaplatil, platba se vrátila). '
        .'Platba se nesmaže, označí se jako stornovaná a doklad bude znovu k úhradě. Storno vždy potvrdí řemeslník. '.CardAnswerHints::ON_CARD_OR_HERE.' '
        .'Platby zakázky, nebo zákazníka, když doklad zakázku nemá, najde nástroj sám; když jich je víc, vrátí je a ty se zeptej, kterou myslí.';

    private const string SCHEMA = '{"type":"object","properties":{'
        .'"job_id":{"type":["string","null"],"description":"ID zakázky, ke které platba patří (z výsledku hledání nebo kontextu); null, když doklad zakázku nemá."},'
        .'"person_id":{"type":["string","null"],"description":"ID nebo adresa zákazníka (people/…) z výsledku hledání, když job_id je null; nástroj projde platby na všech jeho dokladech. Jinak null."},'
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
     * Karta storna vybrané platby s jejím textem ve výsledku (review #1680 S1, společná cesta #1685): Bára zopakuje
     * částku a datum platby, kterou opravdu poslala, ne slovo řemeslníka. Jinak rada modelu (kterou platbu, žádná není).
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        return $this->cards->raise($call, $run, function () use ($call, $run): Deferral|ToolOutcome {
            $paymentId = ReversalTarget::payment($call, $run);
            if ($paymentId instanceof ToolOutcome) {
                return $paymentId;
            }
            $input = ['payment_id' => $paymentId];

            return new Deferral(app(TurnSubjects::class)->proposalSubjectOf($run->turn), (string) $this->command->text($input), new CommandCall(ReversePaymentCommand::NAME, $input));
        }, self::FAILED, self::REPLACING, cardInResult: true);
    }
}
