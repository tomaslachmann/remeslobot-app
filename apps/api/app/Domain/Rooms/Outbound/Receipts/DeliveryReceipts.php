<?php

namespace App\Domain\Rooms\Outbound\Receipts;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\RecordDispatch;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\WithdrawalQuestions;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;

/**
 * Zápis doručenky poskytovatele ke zprávě firmy (#1034, ADR 0038): zprávu a pokus najde podle reference
 * pokusu ({@see Addressee::attemptOf()}) a stav zapíše stávajícím {@see RecordDispatch} pro týž pokus.
 * Přechody hlídá {@see OutboundStatus::canMoveTo()}, takže doručenka je monotónní: starší stav novější
 * nepřepíše a opožděná doručenka starého pokusu nic nezmění. Opakovanou zastaví idempotenční klíč podle
 * zprávy, pokusu a stavu; druhý krok v deníku nevznikne.
 *
 * Zpráva, o které se neví, jestli odešla (`unknown`), a kterou doručenka hlásí jako doručenou, projde
 * přes `sent`: §9.4 nedovolí `unknown → delivered`. Tím je výsledek známý a dispečer už řemeslníka
 * nezeptá „Poslat znovu?“ (dohledává jen `unknown`). Kartu „Poslat znovu?“, kterou už k pokusu založil,
 * parťák stáhne stejně jako jiné návrhy, kterých se realita změnila ({@see WithdrawProposal}): po doručence
 * by schválení skončilo jen `not_resendable`.
 *
 * Společné pro kanály: adaptér poskytovatele (SMS Vonage, e-mail #244) jen převede svůj stav.
 * Nedoručená zpráva (`failed`) zůstane v historii místnosti se stavem. Co s ní, je společné pro všechny kanály (#1592):
 * změna stavu dá Báře podnět k zamyšlení nad místností a složka jí ukáže, co nedošlo, proč a kudy jde člověku napsat
 * jinak (`UndeliveredItems`); jiným kanálem zprávu pošle jako každou svou, jinak to řekne řemeslníkovi.
 */
final readonly class DeliveryReceipts
{
    /**
     * Pokus ještě nemá výsledek odeslání: doručenka předběhla zápis po přijetí poskytovatelem (souběh
     * s `RecordDispatch` dispečera), poskytovatel ji má zopakovat.
     */
    private const array BEFORE_RESULT = [OutboundStatus::Queued, OutboundStatus::Dispatching];

    /** Pokus, o kterém už se ví, jak dopadl: otázka „Poslat znovu?“ k němu nemá smysl. */
    private const array KNOWN_RESULT = [OutboundStatus::Sent, OutboundStatus::Delivered, OutboundStatus::Read, OutboundStatus::Failed];

    public function __construct(private Actions $actions, private WithdrawalQuestions $questions) {}

    /**
     * Zapíše doručenku ke zprávě firmy `$companyId`. {@see ReceiptOutcome::Retry}, když pokus ještě nemá výsledek
     * odeslání a poskytovatel má doručenku zopakovat; {@see ReceiptOutcome::Unmatched} u neznámé reference, cizí
     * zprávy a pokusu, který zpráva nemá; jinak {@see ReceiptOutcome::Matched}, i když se nic nezměnilo (opakovaná
     * nebo opožděná doručenka). Do logu jdou jen ID, ne obsah ani čísla.
     */
    public function record(string $companyId, DeliveryReceipt $receipt): ReceiptOutcome
    {
        $trace = ['provider' => $receipt->provider, 'provider_message_id' => $receipt->providerMessageId];
        $attempt = Addressee::attemptOf($receipt->reference);
        $message = $attempt === null ? null : CompanyContext::run($companyId, fn () => RoomMessage::query()
            ->whereKey($attempt[0])
            ->where('direction', MessageDirection::Outbound->value)
            ->where('channel', $receipt->channel)
            ->first());
        if ($attempt === null || $message === null || $attempt[1] > $message->attempt) {
            Log::warning('Doručenka k neznámé zprávě; nic se nezměnilo.', $trace);

            return ReceiptOutcome::Unmatched;
        }
        [, $number] = $attempt;
        if ($message->attempt === $number && in_array($message->status, [null, ...self::BEFORE_RESULT], true)) {
            Log::info('Doručenka předběhla výsledek odeslání; poskytovatel ji zopakuje.', [...$trace, 'message_id' => $message->id]);

            return ReceiptOutcome::Retry;
        }
        foreach (self::path($message->status, $receipt->status) as $status) {
            $reason = $status === OutboundStatus::Failed ? $receipt->reason : null;
            // Klíč nese i důvod: `rejected` a `undeliverable` jsou týž stav s jiným vstupem akce.
            $result = $this->actions->run(
                Actor::system($companyId),
                new RecordDispatch($message->id, $number, $status, $receipt->provider, $receipt->providerMessageId, $reason),
                "outbound:{$message->id}:{$number}:receipt:{$status->value}".($reason === null ? '' : ":{$reason}"),
            );
            if (! $result->ok()) {
                Log::warning('Doručenka se nezapsala.', [...$trace, 'message_id' => $message->id, 'reason' => $result->reason]);
            }
            if (($result->data['applied'] ?? false) !== true) {
                break;
            }
        }
        // Rozhoduje stav po zápisu, ne stav před ním: opakovaná doručenka tak dorovná i stažení, které minule spadlo.
        $current = CompanyContext::run($companyId, fn () => RoomMessage::query()->whereKey($message->id)->where('attempt', $number)->first());
        if ($current !== null && in_array($current->status, self::KNOWN_RESULT, true)) {
            $this->withdrawResendQuestion($companyId, $message, $number);
        }

        return ReceiptOutcome::Matched;
    }

    /**
     * Stáhne otevřené karty otázek ke zprávě („Poslat znovu?“) z pokusu `$attempt`, který je aktuálním pokusem
     * zprávy a už má známý výsledek. Karty najde podle klíče z modulu otázky, jako vrácení přiřazení; karta jiného
     * pokusu zůstane.
     */
    private function withdrawResendQuestion(string $companyId, RoomMessage $message, int $attempt): void
    {
        foreach ($this->questions->all() as $question) {
            $prefix = $question->keyPrefix($message->id)."{$attempt}:";
            $cards = CompanyContext::run($companyId, fn () => Proposal::query()
                ->where('subject_type', RoomSubject::NAME)->where('subject_id', $message->room_id)
                ->where('status', ProposalStatus::Pending->value)
                ->where('idempotency_key', 'like', "{$prefix}%")
                ->get()->all());
            foreach ($cards as $card) {
                $result = $this->actions->run(Actor::assistant($companyId), new WithdrawProposal($card->id), "outbound:{$message->id}:{$attempt}:receipt:withdraw:{$card->id}");
                if (! $result->ok()) {
                    Log::warning('Kartu „Poslat znovu?“ po doručence nešlo stáhnout.', ['proposal_id' => $card->id, 'reason' => $result->reason]);
                }
            }
        }
    }

    /**
     * Stavy, kterými zpráva v `$from` dojde do `$to`: přímo, nebo přes `sent`, když přímý přechod §9.4
     * nedovolí a přes odeslání ano (`unknown → sent → delivered`).
     *
     * @return list<OutboundStatus>
     */
    private static function path(?OutboundStatus $from, OutboundStatus $to): array
    {
        $viaSent = $from !== null && ! $from->canMoveTo($to) && $from->canMoveTo(OutboundStatus::Sent) && OutboundStatus::Sent->canMoveTo($to);

        return $viaSent ? [OutboundStatus::Sent, $to] : [$to];
    }
}
