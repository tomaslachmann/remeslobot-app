<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\Types\Approval\AnsweredCustomerMessage;
use App\Domain\Rooms\Outbound\ApprovedMessages;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Support\Text\Shortened;

/**
 * Zpráva zákazníkovi z vyřízené karty neodešla (#1819, zakladatel 25. 12. 2026 k „ne“ na kartě zprávy): fakta pro model,
 * ne pokyn. Řemeslník kartu zamítl, stáhl, příkaz neprošel, nebo se schválená zpráva stáhla, vrátila či nedošla („Stejně
 * jako po „ne“ (Doporučeno)“). Karta, kterou stáhla Bára nebo kód, sem nepatří: nahradila ji jiná odpověď.
 *
 * `customer_waiting` říká, jestli zákazník na tu zprávu čeká ({@see RelayedAnswers::answersCustomer()}) a od vyřízení karty
 * mu nic jiného neodešlo. Jediná definice; tah, historie i Hlídač ji dostávají výtahem karty (`CardOutcomes::of()`).
 * Čte ve firmě z `CompanyContext::run()` volajícího. TODO(#746): bez evalu.
 *
 * @phpstan-type UnsentFacts array{message?: array{text: string, truncated?: true, status: string}, customer_waiting?: bool}
 */
final readonly class UnsentMessages
{
    /** Stav zprávy, která z karty vůbec nevznikla; ostatní stavy jsou {@see OutboundStatus}. */
    public const string NOT_SENT = 'not_sent';

    public function __construct(private RelayedAnswers $answers, private AnsweredCustomerMessage $answered, private CustomerOutbox $outbox) {}

    /**
     * @param  string|null  $status  stav odchozí zprávy karty ({@see ApprovedMessages}); `null` = žádná nevznikla
     * @return UnsentFacts prázdné u karty bez zprávy zákazníkovi i u zprávy, která odešla nebo odchází
     */
    public function factsOf(Proposal $card, ?string $roomId, ?string $status): array
    {
        $text = $status === null && ! $card->erased() && $this->answered->unsent($card) ? $this->answers->messageOf($card) : null;
        $dropped = $status !== null && in_array(OutboundStatus::tryFrom($status), OutboundStatus::dropped(), true);
        if ($text === null && ! $dropped) {
            return [];
        }

        return [...($text === null ? [] : ['message' => self::unsent($text)]), 'customer_waiting' => $this->customerWaits($card, $roomId)];
    }

    private function customerWaits(Proposal $card, ?string $roomId): bool
    {
        return $roomId !== null && $card->settled_at !== null && $this->answers->answersCustomer($card) && ! $this->outbox->sentSince($roomId, $card->settled_at);
    }

    /** @return array{text: string, truncated?: true, status: string} */
    private static function unsent(string $text): array
    {
        $short = Shortened::to($text, ApprovedMessages::MAX_LENGTH);

        return ['text' => $short, ...($short === $text ? [] : ['truncated' => true]), 'status' => self::NOT_SENT];
    }
}
