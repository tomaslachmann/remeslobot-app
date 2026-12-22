<?php

namespace App\Domain\Assistant\Outgoing\Dictated;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\DictatedMessage\DictatedMessageCheck;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Outgoing\Draft;
use App\Domain\Assistant\Outgoing\Limits;
use App\Domain\Assistant\Outgoing\Malformed;
use App\Domain\Assistant\Outgoing\OutgoingChannel;
use App\Domain\Assistant\Outgoing\StepTally;
use App\Domain\Assistant\Outgoing\Tally;
use App\Domain\Assistant\Tools\AttemptFailure;
use App\Domain\Assistant\Tools\CancelAppointment\CancelAppointmentTool;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationCheck;
use App\Domain\Assistant\Tools\OfferAppointment\OfferAppointmentTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\RescheduleAppointmentTool;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Support\Tenancy\CompanyContext;

/**
 * Zpráva zákazníkovi z nástroje termínu na pokyn řemeslníka (návrh §2.2 V2, #181): nabídka času `offer_appointment`
 * (#1599), zrušení `cancel_appointment` a přesun `reschedule_appointment`, se stropem pokusů společným v tahu (#2064).
 * Kontrola proti jeho diktátu vždy, nálezy i formální neúspěchy (tvrzení bez id jeho zprávy) každý se stropem
 * {@see DictationCheck::MAX_FAILED_CALLS} (#1733); odmítnutí cesty před kontrolou (zákaz, nedosažitelný zákazník) nástroj
 * označí {@see AttemptFailure::Refusal} a pokus nespotřebuje (#2051). Tah řemeslníka chybou nekončí: zákazníkovi z něj nic nejde, zálohou je odpověď řemeslníkovi, takže když
 * pokusy dojdou, dostane Bára pokyn to nezkoušet ({@see DictationCheck::GAVE_UP}). Zálohu kanál nemá.
 *
 * Návrh nese v podkladech (`basis`) opory tvrzení z rozhovoru řemeslníka pod klíčem, který čte druh kontroly, jak je
 * složil {@see DictationCheck}, a u nástrojů termínů i čas, který do zprávy doplnil kód ({@see FilledTime}).
 */
final readonly class DictatedChannel implements OutgoingChannel
{
    public const string NAME = 'dictated';

    /** Jak šev říká zprávě, která se nepřipravila; bez slovníku mechaniky karet (směr #2153). */
    private const string UNSENT = 'Nic se nepřipravilo';

    public function name(): string
    {
        return self::NAME;
    }

    public function checkKind(): string
    {
        return DictatedMessageCheck::NAME;
    }

    public function limits(): Limits
    {
        return new Limits(DictationCheck::MAX_FAILED_CALLS, DictationCheck::MAX_FAILED_CALLS, DictationCheck::GAVE_UP, endsTurn: false);
    }

    public function tally(): Tally
    {
        return new StepTally(OfferAppointmentTool::NAME, CancelAppointmentTool::NAME, RescheduleAppointmentTool::NAME);
    }

    public function unsent(): string
    {
        return self::UNSENT;
    }

    public function finding(string $listed): Malformed
    {
        return DictationCheck::refused("Tohle ve zprávě řemeslník neřekl: {$listed}.");
    }

    /** Důvod přehraného neúspěchu kroky neukládají (zpráva, opora tvrzení i založení karty), text žádný nehádá. */
    public function replayed(): string
    {
        return DictationCheck::NOT_DRAFTED;
    }

    public function checks(AssistantTurn $turn, Draft $draft): bool
    {
        return true;
    }

    /**
     * Zpráva tak, jak ji napsala Bára (s místem času, který doplní kód, #2064), opory tvrzení, čas od kódu s původem
     * (`times`, {@see FilledTime}) a jméno řemeslníka, když ho kód zná.
     */
    public function evidence(AssistantTurn $turn, Draft $draft): array
    {
        $owner = ConversationOwner::of($turn);
        $name = CompanyContext::run($turn->companyId, fn (): ?string => TradesmanProfile::accountName($owner));

        return ['message' => $draft->written, ...$draft->basis, ...($name === null ? [] : ['tradesman_name' => $name])];
    }

    public function fallback(AssistantTurn $turn, Draft $draft): null
    {
        return null;
    }
}
