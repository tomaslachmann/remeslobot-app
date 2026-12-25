<?php

namespace App\Domain\Assistant\Outgoing\Dictated;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\Kinds\InitiatedMessage\InitiatedMessageCheck;
use App\Domain\Assistant\Internal\RestoredTurn;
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

/**
 * Zpráva zákazníkovi z nástroje termínu na pokyn řemeslníka (návrh §2.2 V2, #181): nabídka času `offer_appointment`
 * (#1599), zrušení `cancel_appointment` a přesun `reschedule_appointment`, se stropem pokusů společným v tahu (#2064).
 * Kontrola proti jeho diktátu vždy, nálezy i formální neúspěchy (nevyplněné místo času v textu) každý se stropem
 * {@see DictationCheck::MAX_FAILED_CALLS} (#1733); odmítnutí cesty před kontrolou (zákaz, nedosažitelný zákazník) nástroj
 * označí {@see AttemptFailure::Refusal} a pokus nespotřebuje (#2051). Tah řemeslníka chybou nekončí: zákazníkovi z něj nic nejde, zálohou je odpověď řemeslníkovi, takže když
 * pokusy dojdou, dostane Bára pokyn to nezkoušet ({@see DictationCheck::GAVE_UP}). Zálohu kanál nemá.
 *
 * Kontrola je táž jako u `write_customer` ({@see InitiatedMessageCheck}, jediná kontrola slov řemeslníka, #2064):
 * návrh nese v podkladech (`basis`) ve tvaru zahajované zprávy text s místem času, jeho slova jako `tradesman_said`
 * a u nástrojů termínů i čas, který do zprávy doplnil kód ({@see FilledTime}), jak je složil {@see DictationCheck}.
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
        return InitiatedMessageCheck::NAME;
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

    public function checks(RestoredTurn $restored, Draft $draft): bool
    {
        return true;
    }

    /** Podklady připravil {@see DictationCheck} ve tvaru zahajované zprávy; za koho Bára mluví, je mezi `facts`. */
    public function evidence(RestoredTurn $restored, Draft $draft): array
    {
        return $draft->basis;
    }

    public function fallback(AssistantTurn $turn, Draft $draft): null
    {
        return null;
    }
}
