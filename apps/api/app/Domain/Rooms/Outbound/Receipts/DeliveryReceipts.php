<?php

namespace App\Domain\Rooms\Outbound\Receipts;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\RecordDispatch;
use App\Domain\Rooms\Outbound\Dispatch\Addressee;
use App\Domain\Rooms\Outbound\OutboundStatus;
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
 * nezeptá „Poslat znovu?“ (dohledává jen `unknown`).
 *
 * Společné pro kanály: adaptér poskytovatele (SMS Vonage, e-mail #244) jen převede svůj stav.
 * Nedoručená zpráva (`failed`) zůstane v historii místnosti se stavem. TODO(#244): oznámení řemeslníkovi
 * o nedoručené zprávě staví #244 pro e-mail; má být společné nad stavem `failed` pro všechny kanály, i SMS.
 */
final readonly class DeliveryReceipts
{
    /**
     * Pokus ještě nemá výsledek odeslání: doručenka předběhla zápis po přijetí poskytovatelem (souběh
     * s `RecordDispatch` dispečera), poskytovatel ji má zopakovat.
     */
    private const array BEFORE_RESULT = [OutboundStatus::Queued, OutboundStatus::Dispatching];

    public function __construct(private Actions $actions) {}

    /**
     * Zapíše doručenku ke zprávě firmy `$companyId`. `false` jen tehdy, když pokus ještě nemá výsledek
     * odeslání a poskytovatel má doručenku zopakovat. Jinak `true`, i když se nic nezměnilo: neznámá
     * reference, cizí zpráva, opakovaná nebo opožděná doručenka. Do logu jdou jen ID, ne obsah ani čísla.
     */
    public function record(string $companyId, DeliveryReceipt $receipt): bool
    {
        $trace = ['provider' => $receipt->provider, 'provider_message_id' => $receipt->providerMessageId];
        $attempt = Addressee::attemptOf($receipt->reference);
        $message = $attempt === null ? null : CompanyContext::run($companyId, fn () => RoomMessage::query()
            ->whereKey($attempt[0])
            ->where('direction', MessageDirection::Outbound->value)
            ->where('channel', $receipt->channel)
            ->first());
        if ($attempt === null || $message === null) {
            Log::warning('Doručenka k neznámé zprávě; nic se nezměnilo.', $trace);

            return true;
        }
        [, $number] = $attempt;
        if ($message->attempt === $number && in_array($message->status, [null, ...self::BEFORE_RESULT], true)) {
            Log::info('Doručenka předběhla výsledek odeslání; poskytovatel ji zopakuje.', [...$trace, 'message_id' => $message->id]);

            return false;
        }
        foreach (self::path($message->status, $receipt->status) as $status) {
            $result = $this->actions->run(
                Actor::system($companyId),
                new RecordDispatch($message->id, $number, $status, $receipt->provider, $receipt->providerMessageId, $status === OutboundStatus::Failed ? $receipt->reason : null),
                "outbound:{$message->id}:{$number}:receipt:{$status->value}",
            );
            if (! $result->ok()) {
                Log::warning('Doručenka se nezapsala.', [...$trace, 'message_id' => $message->id, 'reason' => $result->reason]);
            }
            if (($result->data['applied'] ?? false) !== true) {
                break;
            }
        }

        return true;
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
