<?php

namespace App\Domain\Assistant\Tools\RelayBillingDetails;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Tool;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\BillingDetails\BillingDetailsInput;
use App\Domain\Assistant\Tools\CommandCards\CommandCards;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\TurnTool;
use App\Domain\BusinessRegister\RegisterRejected;
use App\Domain\BusinessRegister\RegisterSearch;
use App\Domain\People\Billing\BillingDetails;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\DetailsCard\DetailsCard;
use App\Domain\Proposals\Commands\SetPersonBillingDetails\SetPersonBillingDetailsCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;

/**
 * Fakturační údaje od zákazníka `relay_billing_details` (#1564, story #1562 UC-5): zákazník napíše, na co mu fakturovat,
 * a Bára to pošle, jak to zaznělo. Je-li v tom IČO, kód firmu dohledá v registru stejnou službou jako karta údajů firmy
 * ({@see RegisterSearch::registered()}) a na kartu dá údaje z registru; registr ji nevede, zanikla, nebo neodpovídá,
 * jde na kartu, co zákazník napsal, s poznámkou proč. Co zákazník neřekl, doplní kód na kartu z uložených údajů člověka
 * (review #1939 S2): karta tak ukáže jen skutečnou změnu a nic nesmaže mlčky; najde-li registr firmu, platí celé údaje
 * z registru. Řemeslník dostane stejnou kartu jako od `propose_billing_details`
 * ({@see SetPersonBillingDetailsCommand}) s větou o původu; bez jeho souhlasu se nic nezapíše. Jen v režimu zákazník,
 * člověk je zákazník místnosti tahu, nikdy argument modelu: zákazník tak mění jen svoje údaje a cizí nevidí.
 *
 * Zákazník se o kartě ani o uložených údajích nic nedozví: výsledek pro model je u nové, nahrazené i už čekající karty
 * i u údajů, které už zapsané jsou, stejný, bez id karty (review #1939 S1 a L2), a nese událost u řemeslníka
 * ({@see REACHED}), o kterou kontrola odpovědi opře „předala jsem to“.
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

    /** TODO(#746): změna textu pro model bez evalu. Zákaznická verze {@see CommandCards::DECIDED_MEANWHILE} (review #1939 L1). */
    public const string DECIDED_MEANWHILE = 'Nic se nepředalo: řemeslník mezitím vyřídil fakturační údaje, které zákazník poslal dřív. '
        .'Zavolej relay_billing_details znovu s tím, co chce zákazník změnit; zákazníkovi nic netvrď o údajích, které firma má.';

    /** Kód odmítnutí, když karta nic nemění ({@see SetPersonBillingDetailsCommand::validate()}). */
    private const string UNCHANGED = 'unchanged';

    /** Nová karta nahradí čekající kartu téhož člověka. */
    private const array REPLACING = ['person_id'];

    /** Věta karty o původu údajů, když je zákazník řekl bez IČO, nebo když je kód podle IČO našel v registru. */
    public const string FROM_CUSTOMER = 'Údaje poslal zákazník.';

    public const string FROM_REGISTER = 'Údaje poslal zákazník, firma je podle IČO z registru firem.';

    /** Věta karty za {@see FROM_REGISTER}, když registr přepsal název nebo adresu, které zákazník napsal jinak (review #1939 L3). */
    public const string TOLD_OTHERWISE = 'Zákazník napsal jinak: %s.';

    /** Věta karty, když firmu podle IČO převzít nešlo (kód z {@see RegisterRejected}): údaje jsou, jak je zákazník napsal. */
    public const array AS_TOLD = [
        RegisterRejected::NOT_FOUND => 'Údaje poslal zákazník, jak je napsal: registr firem tohle IČO nevede.',
        RegisterRejected::CEASED => 'Údaje poslal zákazník, jak je napsal: firma s tímhle IČO v registru zanikla.',
        RegisterRejected::UNAVAILABLE => 'Údaje poslal zákazník, jak je napsal: registr firem teď neodpovídal.',
    ];

    /** TODO(#746): změna textu pro model bez evalu. */
    private const string DESCRIPTION = 'Předá řemeslníkovi fakturační údaje, na které chce zákazník fakturovat (třeba na firmu): fakturační název, adresu, IČO a DIČ. '
        .'Pošli jen to, co zákazník sám napsal, nic nedomýšlej; firmu podle IČO dohledá registr sám. Stačí poslat, co chce zákazník změnit: co nepošleš, zůstane, jak je zapsané (adresa se mění celá). '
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
            [$details, $note, $registered] = $this->checked($told);
        } catch (Rejection $rejection) {
            return ToolOutcome::error(self::NOT_HANDED_OVER.$rejection->getMessage().self::ASK_AGAIN);
        }

        return self::handedOver($this->cards->raise($call, $run, function () use ($run, $details, $note, $registered): Deferral|ToolOutcome {
            $person = RoomCustomer::person($run->turn->subjectId);
            if ($person === null) {
                return ToolOutcome::error(self::NO_CUSTOMER);
            }
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            try {
                $input = SetPersonBillingDetailsCommand::input($person->id, $person->version, $registered ? $details : self::completed($details, BillingDetails::of($person)), $note);
                $this->command->validate($input, $subject);
            } catch (Rejection $rejection) {
                // Údaje už zapsané přesně takhle: zákazník nepozná, co firma má (review #1939 L2), výsledek je jako po předání.
                return $rejection->reasonCode === self::UNCHANGED ? new ToolOutcome(self::HANDED_OVER) : ToolOutcome::error(self::NOT_HANDED_OVER.$rejection->getMessage());
            }

            return new Deferral($subject, (string) $this->command->text($input), new CommandCall(SetPersonBillingDetailsCommand::NAME, $input));
        }, self::FAILED, self::REPLACING));
    }

    /**
     * Údaje na kartu, věta o jejich původu a jestli jsou z registru: s IČO z registru, jinak jak je zákazník napsal.
     *
     * @return array{0: BillingDetails, 1: string, 2: bool}
     *
     * @throws Rejection údaje z registru nemají platný tvar
     */
    private function checked(BillingDetails $told): array
    {
        if ($told->ico === null) {
            return [$told, self::FROM_CUSTOMER, false];
        }
        try {
            $business = $this->register->registered($told->ico);
        } catch (RegisterRejected $rejected) {
            return [$told, self::AS_TOLD[$rejected->reasonCode], false];
        }
        $registered = BillingDetails::told($business->name, $business->address, $business->ico->value, $business->dic);

        return [$registered, self::FROM_REGISTER.self::toldOtherwise($told, $registered), true];
    }

    /**
     * Věta karty o názvu a adrese, které zákazník napsal jinak než registr (překlep v IČO řemeslník pozná), jinak prázdná.
     *
     * @throws Rejection
     */
    private static function toldOtherwise(BillingDetails $told, BillingDetails $registered): string
    {
        $changed = $told->changedFields($registered);
        $otherwise = BillingDetails::told(
            in_array('name', $changed, true) ? $told->name : null,
            in_array('address', $changed, true) ? $told->address : null,
            null,
            null,
        );

        return $otherwise->isEmpty() ? '' : ' '.sprintf(self::TOLD_OTHERWISE, implode(', ', DetailsCard::parts($otherwise)));
    }

    /**
     * Údaje od zákazníka doplněné o pole, která neřekl, z uložených údajů (review #1939 S2). Jen na kartu, modelu se nevrací.
     *
     * @throws Rejection
     */
    private static function completed(BillingDetails $told, BillingDetails $stored): BillingDetails
    {
        return BillingDetails::told($told->name ?? $stored->name, $told->address ?? $stored->address, $told->ico ?? $stored->ico, $told->dic ?? $stored->dic);
    }

    /**
     * Stejný výsledek pro novou, nahrazenou i už čekající kartu, bez id karty: zákaznický model o kartách neví (review #1939 S1,
     * vzor `propose_room_assignment`). Chyba zůstane, jak je; jen „karta mezitím vyřízená“ dostane zákaznickou verzi.
     */
    private static function handedOver(ToolOutcome $outcome): ToolOutcome
    {
        if ($outcome->isError) {
            return $outcome->text === CommandCards::DECIDED_MEANWHILE ? ToolOutcome::error(self::DECIDED_MEANWHILE) : $outcome;
        }

        return (new ToolOutcome(self::HANDED_OVER, actionInvocationId: $outcome->actionInvocationId, proposalId: $outcome->proposalId))->reached(self::REACHED);
    }
}
