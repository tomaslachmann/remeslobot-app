<?php

namespace App\Domain\Assistant\Tools\RelayBillingDetails;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ProposeBillingDetails\BillingDetailsInput;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\BusinessRegister\RegisterRejected;
use App\Domain\BusinessRegister\RegisterSearch;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\SetPersonBillingDetails\SetPersonBillingDetailsCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Fakturační údaje od zákazníka `relay_billing_details` (#1564, story #1562 UC-5): zákazník napíše, na co mu fakturovat,
 * a Bára to pošle, jak to zaznělo. Je-li v tom IČO, kód firmu dohledá v registru stejnou službou jako karta údajů firmy
 * ({@see RegisterSearch::registered()}) a na kartu dá údaje z registru; registr ji nevede, zanikla, nebo neodpovídá,
 * jde na kartu, co zákazník napsal, s poznámkou proč. Řemeslník dostane stejnou kartu jako od `propose_billing_details`
 * ({@see SetPersonBillingDetailsCommand}) s větou o původu; bez jeho souhlasu se nic nezapíše. Jen v režimu zákazník,
 * člověk je zákazník místnosti tahu, nikdy argument modelu: zákazník tak mění jen svoje údaje a cizí nevidí.
 *
 * Zákazník se o kartě ani o uložených údajích nic nedozví: výsledek pro model je u nové, nahrazené i už čekající karty
 * stejný a nese událost u řemeslníka ({@see REACHED}), o kterou kontrola odpovědi opře „předala jsem to“.
 * Nová karta nahradí čekající kartu téhož člověka v místnosti ({@see CommandCards}). Registr se ptá dřív, než
 * {@see CommandCards::raise()} otevře kontext firmy: na vnější službu se nečeká v transakci.
 *
 * Třída nástroje je zápis bez dopadu ven (`RaiseProposal`, jako `propose_room_assignment`): zakládá jen kartu.
 */
final readonly class RelayBillingDetailsTool implements TurnTool
{
    public const string NAME = 'relay_billing_details';

    /** Událost u řemeslníka pro kontrolu odpovědi: dostal fakturační údaje od zákazníka ke schválení. */
    public const string REACHED = 'billing_details_delivered';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string HANDED_OVER = 'Fakturační údaje má řemeslník ke schválení, zapíšou se až s jeho souhlasem. '
        .'Zákazníkovi řekni jen, že jsi je předala; neříkej, že jsou zapsané, ani nic o údajích, které firma už má.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NO_CUSTOMER = 'V místnosti není zákazník, ke kterému by údaje patřily, nic se nepředalo. Předej je řemeslníkovi přes ask_tradesman.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string NOTHING_TOLD = 'Nic se nepředalo: pošli fakturační údaje, které zákazník napsal.';

    private const string NOT_HANDED_OVER = 'Nic se nepředalo: ';

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string ASK_AGAIN = ' Zeptej se zákazníka znovu, nic nedomýšlej.';

    private const string FAILED = 'Předání nešlo založit';

    /** Nová karta nahradí čekající kartu téhož člověka. */
    private const array REPLACING = ['person_id'];

    /** Věta karty o původu údajů, když je zákazník řekl bez IČO, nebo když je kód podle IČO našel v registru. */
    public const string FROM_CUSTOMER = 'Údaje poslal zákazník.';

    public const string FROM_REGISTER = 'Údaje poslal zákazník, firma je podle IČO z registru firem.';

    /** Věta karty, když firmu podle IČO převzít nešlo (kód z {@see RegisterRejected}): údaje jsou, jak je zákazník napsal. */
    public const array AS_TOLD = [
        RegisterRejected::NOT_FOUND => 'Údaje poslal zákazník, jak je napsal: registr firem tohle IČO nevede.',
        RegisterRejected::CEASED => 'Údaje poslal zákazník, jak je napsal: firma s tímhle IČO v registru zanikla.',
        RegisterRejected::UNAVAILABLE => 'Údaje poslal zákazník, jak je napsal: registr firem teď neodpovídal.',
    ];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Předá řemeslníkovi fakturační údaje, na které chce zákazník fakturovat (třeba na firmu): fakturační název, adresu, IČO a DIČ. '
        .'Pošli jen to, co zákazník sám napsal, nic nedomýšlej; firmu podle IČO dohledá registr sám. Údaje se nahradí celé, tak pošli všechny, které zákazník v rozhovoru řekl, i dřívější. '
        .'Zapíšou se až se souhlasem řemeslníka. Volej dřív než reply_customer: odpovědí tah končí.';

    public function __construct(private CommandCards $cards, private SetPersonBillingDetailsCommand $command, private RegisterSearch $register) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function definition(): Tool
    {
        return new Tool(self::NAME, self::DESCRIPTION, json_encode(['type' => 'object', 'properties' => BillingDetailsInput::properties()], StrictSchema::JSON_FLAGS));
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
        return [AssistantMode::Customer];
    }

    /**
     * Karta řemeslníkovi, nebo proč nevznikla (místnost bez zákazníka, nic neřekl, neplatné IČO, DIČ či stát, nic se
     * nemění). Obnovený tah registr znovu nečte, karta založená klíčem volání už čeká.
     */
    public function run(ToolCall $call, ToolRun $run): ToolOutcome
    {
        $raised = $this->cards->raised($run, self::FAILED);
        if ($raised !== null) {
            return self::handedOver($raised);
        }
        if (CompanyContext::run($run->turn->companyId, fn () => RoomCustomer::of($run->turn->subjectId)) === null) {
            return ToolOutcome::error(self::NO_CUSTOMER);
        }
        try {
            $told = BillingDetailsInput::told($call->input);
            if ($told->isEmpty()) {
                return ToolOutcome::error(self::NOTHING_TOLD);
            }
            [$details, $note] = $this->checked($told);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_HANDED_OVER.$rejection->getMessage().self::ASK_AGAIN);
        }

        return self::handedOver($this->cards->raise($call, $run, function () use ($run, $details, $note): Deferral|ToolOutcome {
            $person = RoomCustomer::person($run->turn->subjectId);
            if ($person === null) {
                return ToolOutcome::error(self::NO_CUSTOMER);
            }
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $input = SetPersonBillingDetailsCommand::input($person->id, $person->version, $details, $note);
            try {
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                return ToolOutcome::error(self::NOT_HANDED_OVER.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SetPersonBillingDetailsCommand::NAME, $input));
        }, self::FAILED, self::REPLACING));
    }

    /**
     * Údaje na kartu a věta o jejich původu: s IČO z registru, jinak jak je zákazník napsal.
     *
     * @return array{0: BillingDetails, 1: string}
     *
     * @throws Rejection údaje z registru nemají platný tvar
     */
    private function checked(BillingDetails $told): array
    {
        if ($told->ico === null) {
            return [$told, self::FROM_CUSTOMER];
        }
        try {
            $business = $this->register->registered($told->ico);
        } catch (RegisterRejected $rejected) {
            return [$told, self::AS_TOLD[$rejected->reasonCode]];
        }

        return [BillingDetails::told($business->name, $business->address, $business->ico->value, $business->dic), self::FROM_REGISTER];
    }

    /** Stejný výsledek pro novou, nahrazenou i už čekající kartu; chyba zůstane, jak je. */
    private static function handedOver(ToolOutcome $outcome): ToolOutcome
    {
        return $outcome->isError ? $outcome : $outcome->saying(self::HANDED_OVER)->reached(self::REACHED);
    }
}
