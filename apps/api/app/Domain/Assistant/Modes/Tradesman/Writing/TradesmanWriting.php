<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\InitiatedMessage\Writing\CustomerWriting;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Outgoing\InstructedMessage\InstructedMessageChannel;
use App\Domain\Assistant\Tools\DraftCustomerMessage\DraftCustomerMessageTool;
use App\Domain\Assistant\Tools\PendingNotice;
use App\Domain\Assistant\Tools\PersonTargets;
use App\Domain\Assistant\Tools\Recipient\CustomerRecipient;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WriteCustomer\OwnTextAgreement;
use App\Domain\Assistant\Tools\WriteCustomer\WriteCustomerTool;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;

/**
 * Bára píše zákazníkovi z rozhovoru s řemeslníkem (#1997): doptání nebo vzkaz na jeho pokyn svými slovy, pod dohodou
 * o zprávách (zakladatel 13. 12. 2026: „ano? to je clekem core feunkionalita báry proč by to neměla umět ?“). Příjemce
 * je z databáze jako u karty se zněním ({@see CustomerRecipient}: `room_id`, `person_id`, číslo nebo celé jméno); kdo
 * ještě nenapsal, dostane místnost na zapsaný kontakt ({@see ReachableRoom::open()}).
 *
 * Zpráva jde s původem `tradesman` (režim ji předá s {@see TurnMode::proposalOrigin()}): odejde hned v kterémkoli kanálu,
 * bez tichých hodin a mimo strop zahajovaných zpráv (zakladatel 16. 12. 2026: „Na můj pokyn odejde hned (Doporučeno)“).
 * Zákaz kontaktu ani „nikdy nezahajuj“ ji jako zprávu na pokyn řemeslníka nedrží, režim „mluvím jen já“ ano.
 * Představení při prvním kontaktu přidá převzetí jako u každé zprávy parťáka.
 * TODO(#1997): větu o představení (`OpeningBrief`) má v kontextu jen Hlídač; tady se příjemce určí až voláním, takže model
 * o představení předem neví a při prvním kontaktu může zákazníka pozdravit podruhé.
 *
 * Tah zprávou nekončí: nejvýš jedna zpráva témuž zákazníkovi za tah, pak Bára řemeslníkovi řekne, co napsala; oznámení
 * navíc nevzniká. Chybí-li dohoda o zprávách, nebo říká „zeptej se“, nástroj odmítne a cesta je karta se zněním
 * ({@see DraftCustomerMessageTool}). Dohoda se bere z kontejneru až při volání jako u Hlídače.
 */
final readonly class TradesmanWriting implements CustomerWriting
{
    /** TODO(#746): nový text pro model bez evalu. */
    public const string SENT = 'Zpráva je zařazená a zákazníkovi odejde hned. Pokračuj a v odpovědi řemeslníkovi krátce řekni, co jsi zákazníkovi napsala nebo na co ses ho zeptala.';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string ASK_FIRST = 'Podle dohody s řemeslníkem se ho na zprávu zákazníkovi nejdřív ptáš: sama ji neposíláš, nic neodešlo. Připrav ji na kartu se zněním (draft_customer_message), ať ji schválí.';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string NO_AGREEMENT = 'Na vlastní zprávy zákazníkům s řemeslníkem nemáš dohodu: sama ji neposíláš, nic neodešlo. Připrav ji na kartu se zněním (draft_customer_message), ať ji schválí.';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string SILENT = 'S tímhle zákazníkem mluví jen řemeslník (režim „mluvím jen já“): sama mu nepíšeš, nic neodešlo. Co mu chce vzkázat, připrav na kartu se zněním (draft_customer_message).';

    /** TODO(#746): nový text pro model bez evalu. */
    public const string ALREADY = 'Tomuhle zákazníkovi jsi v tomhle tahu už napsala, druhá zpráva neodejde. Co chceš doplnit, řekni řemeslníkovi.';

    public const string AFTER_CANDIDATES = 'Nic neodešlo. Sedí-li jeho věta na jediného kandidáta, pošli to znovu s jeho person_id. Když je jich víc nebo věta nesedí, zeptej se řemeslníka, koho myslí.';

    public const string CONFLICT = 'Nic neodešlo: room_id a person_id nebo jméno neukazují na téhož člověka. Pošli to znovu jen s jedním z nich, s tím, které sedí na to, koho myslí řemeslník.';

    public const string UNREACHABLE = 'Tomuhle člověku teď nemáš kam napsat, nic neodešlo. Řekni to řemeslníkovi a nabídni mu, co jde, třeba číslo přes get_person_contact.';

    /** Kolik lidí se stejným jménem model dostane na výběr (stejně jako `draft_customer_message`). */
    private const int CANDIDATES = 5;

    public function name(): string
    {
        return AssistantMode::Tradesman->value;
    }

    public function channel(): string
    {
        return InstructedMessageChannel::NAME;
    }

    /** Zákazníka určí až volání ({@see target()}); tah řemeslníka zákazníka nemá. */
    public function person(ToolCall $call, AssistantTurn $turn): ?string
    {
        return null;
    }

    /** Strop je na zákazníka, ne na tah: hlídá ho {@see refusal()}, až je příjemce známý. */
    public function already(ToolRun $run): ?ToolOutcome
    {
        return null;
    }

    public function target(ToolCall $call, ToolRun $run): array|ToolOutcome
    {
        $found = CustomerRecipient::of($call, self::CANDIDATES, self::CONFLICT);
        if ($found instanceof ToolOutcome) {
            return $found;
        }
        [$person, $candidates] = $found;
        if ($person === null) {
            return PersonTargets::unresolved(WriteCustomerTool::NAME, $candidates, self::AFTER_CANDIDATES)->touching(...PersonTargets::addresses($candidates));
        }
        $room = app(ReachableRoom::class)->open($run->actor(), $person->id, $run->idempotencyKey);

        return $room === null
            ? (new ToolOutcome(self::UNREACHABLE))->touching(...PersonTargets::addresses([$person]))
            : ['room_id' => $room, 'person_id' => $person->id, 'job_id' => null];
    }

    /**
     * Druhá zpráva témuž zákazníkovi v tahu, „mluvím jen já“ a dohoda o zprávách. Odmítnutí dohody má cestu na kartu se
     * zněním místo otázky řemeslníkovi: s ním Bára právě mluví.
     */
    public function refusal(ToolRun $run, array $target, ?string $topic): ?string
    {
        if ($this->handedTo($run, $target['room_id'])) {
            return self::ALREADY;
        }
        if (CustomerStop::silent($target['room_id'], allowedWhenSilent: false) !== null) {
            return self::SILENT;
        }
        $refusal = app(OwnTextAgreement::class)->refusal($run, $target['room_id'], $target['person_id'], $topic);

        return $refusal === null ? null : [OwnTextAgreement::ASK_FIRST => self::ASK_FIRST, OwnTextAgreement::NO_AGREEMENT => self::NO_AGREEMENT][$refusal];
    }

    public function queued(): string
    {
        return self::SENT;
    }

    public function endsTurn(): bool
    {
        return false;
    }

    /** Co napsala, řekne Bára řemeslníkovi v odpovědi; oznámení navíc nevzniká. */
    public function notice(ToolCall $call, ToolRun $run, ?string $topic): ?PendingNotice
    {
        return null;
    }

    /**
     * Přijaly už odchozí zprávy do místnosti `$room` zprávu z jiného volání `write_customer` tohoto tahu? Počítá jen
     * zprávy pod klíčem volání, ne karty: karta se zněním (`draft_customer_message`) zprávou není a vlastní text témuž
     * zákazníkovi neblokuje (pojistka Hlídače „jedna zpráva nebo karta na tah“, `TemplateGuards::already()`, tady neplatí).
     */
    private function handedTo(ToolRun $run, string $room): bool
    {
        $keys = array_values(array_diff(app(TurnJournal::class)->steps($run->turn)->callKeys(WriteCustomerTool::NAME), [$run->idempotencyKey]));

        return $keys !== [] && RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($room))->whereIn('idempotency_key', $keys)
            ->where('direction', MessageDirection::Outbound)->exists();
    }
}
