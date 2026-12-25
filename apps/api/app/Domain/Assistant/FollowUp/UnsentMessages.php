<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\FollowUp\LeftWaiting\CustomerLeftWaiting;
use App\Domain\Company\Company;
use App\Domain\Proposals\NotCarriedOut;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Text\Shortened;
use App\Support\Time\IsoTimeRange;

/**
 * Zpráva zákazníkovi z vyřízené karty neodešla (#1819, zakladatel 25. 12. 2026 k „ne“ na kartě zprávy): fakta pro model,
 * ne pokyn. Řemeslník kartu zamítl, stáhl, příkaz neprošel, nebo se schválená odpověď stáhla, vrátila či nedošla („Stejně
 * jako po „ne“ (Doporučeno)“). Karta, kterou stáhla Bára nebo kód, sem nepatří: nahradila ji jiná odpověď.
 *
 * `customer_waiting` říká, jestli se zákazník ptal ({@see self::question()}) a nikdo mu od té doby neodpověděl
 * ({@see RoomResponses::answeredBeside()}); `customer_waiting_since` je čas jeho zprávy. U karty bez vazby na jeho zprávu
 * klíče chybí: čekat může, ale z karty se to neví. Jediná definice: tah řemeslníka ji má ve výtahu karty (`CardOutcomes`),
 * Hlídač ve složce. Čte ve firmě z `CompanyContext::run()` volajícího. TODO(#746): bez evalu.
 *
 * TODO(#1819): schválená karta „Poslat nabídku?“, jejíž zpráva se stáhla nebo vrátila, fakta nemá: zpráva od příkazu karty
 * nenese `proposal_id`, takže se neví, která to je.
 *
 * @phpstan-type UnsentFacts array{message?: array{text: string, truncated?: true, status: string}, customer_waiting?: bool, customer_waiting_since?: string}
 */
final readonly class UnsentMessages
{
    /** Stav zprávy, která z karty vůbec nevznikla; ostatní stavy jsou {@see OutboundStatus}. */
    public const string NOT_SENT = 'not_sent';

    public function __construct(
        private RelayedAnswers $answers,
        private AnswerRelay $relay,
        private NotCarriedOut $notCarriedOut,
        private CustomerFollowUp $followUp,
        private ProposalTypes $types,
        private RoomTimeline $timeline,
        private RoomResponses $responses,
    ) {}

    /**
     * @param  string|null  $status  stav odchozí zprávy karty ({@see ApprovedMessages}); `null` = žádná nevznikla
     * @return UnsentFacts prázdné u karty bez zprávy zákazníkovi i u zprávy, která odešla nebo odchází
     */
    public function factsOf(Proposal $card, ?string $status): array
    {
        $text = $status === null && ! $card->erased() && $this->notCarriedOut->is($card) ? $this->answers->messageOf($card) : null;
        $dropped = $status !== null && in_array(OutboundStatus::tryFrom($status), OutboundStatus::dropped(), true);
        if ($text === null && ! $dropped) {
            return [];
        }

        return [...($text === null ? [] : ['message' => self::unsent($text)]), ...$this->waiting($card)];
    }

    /** @return array{customer_waiting?: bool, customer_waiting_since?: string} */
    private function waiting(Proposal $card): array
    {
        $asked = $this->question($card);
        if ($asked === null || $asked->created_at === null || $card->settled_at === null) {
            return [];
        }
        // Šablona „ozve se vám sám“ po téhle kartě není odpověď, ale zákazník po ní na zprávu od Báry nečeká.
        // TODO(#1819): až ji kód po „ne“ přestane posílat, tahle větev odejde.
        $told = RoomMessage::kept()->where('idempotency_key', CustomerLeftWaiting::key($card->id))->exists();
        if ($told || $this->responses->answeredBeside($asked->room_id, $asked->id, $card->settled_at)) {
            return ['customer_waiting' => false];
        }

        return ['customer_waiting' => true, 'customer_waiting_since' => IsoTimeRange::instantIn($asked->created_at, Company::current()->timezone)];
    }

    /**
     * Zpráva zákazníka, na kterou měla zpráva z karty odpovědět: u karty z provedení odpovědi řemeslníka („Poslat nabídku?“
     * po slevě ťuknutím; ta visí na zakázce) ta, kvůli které se Bára řemeslníka ptala, jinak ta, na kterou karta z tahu
     * zákazníka odpovídá. `null` = karta na žádnou neodkazuje (začal ji řemeslník nebo myšlení), nebo zpráva zmizela.
     */
    private function question(Proposal $card): ?RoomMessage
    {
        if ($card->follows_id !== null) {
            $answer = $this->relay->answerOf($card->company_id, $card);

            return $answer === null ? null : $this->followUp->customerMessage($answer);
        }
        try {
            $input = $this->types->find($card->type)?->customerInputId($card);
        } catch (Rejection) {
            // Obsah, který dnešní tvar nepřečte, na zprávu neodkazuje.
            return null;
        }
        $room = $input === null || ! $this->answers->fromCustomerTurn($card) ? null : $this->followUp->room($card);

        return $room === null ? null : $this->timeline->replyInput($room, $input);
    }

    /** @return array{text: string, truncated?: true, status: string} */
    private static function unsent(string $text): array
    {
        $short = Shortened::to($text, ApprovedMessages::MAX_LENGTH);

        return ['text' => $short, ...($short === $text ? [] : ['truncated' => true]), 'status' => self::NOT_SENT];
    }
}
