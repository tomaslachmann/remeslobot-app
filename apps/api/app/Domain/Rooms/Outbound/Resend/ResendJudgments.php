<?php

namespace App\Domain\Rooms\Outbound\Resend;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Events\EventLog;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Events\ResendBlocked;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\RoomMessage;

/**
 * Úsudek nad „Poslat znovu?“, když zákazník mezitím napsal (#199, zakladatel 3. 11. 2026: „zalezi co napsal, ne ?
 * kazdy kontext neni stejny muze to byt 1 a muze to byt 2 nebo 3“). Jediné místo, které ví, kdy úsudek vzniká, že
 * ještě čeká a ke které schválené kartě patří. Co se zprávou dál, rozhodne model, ne kód.
 *
 * Úsudek vzniká jen u zprávy, o které se neví, jestli došla (`unknown`), s původem, který převzetí přeověřuje
 * ({@see MessageOrigin::rechecked()}, stejná podmínka jako v `ClaimMessage`): zákazník po ní napsal (přeověření
 * `customer_wrote` z registru {@see Rechecks}, u potvrzené zprávy jen po souhlasu). Vlastní zpráva řemeslníka,
 * odpověď ani předání se nepřeověřují a „Poslat znovu?“ je pošle jako dřív. Zprávu, kterou dispečer stáhl a řemeslník řekl
 * „Poslat i tak“, kód nezastaví: o tom, co se do té doby stalo, rozhodl on sám a přeověření při převzetí počítá jen
 * to, co přišlo po jeho souhlasu (#685).
 *
 * Vědomý okraj (#199): když podnět zastavení nikdy nevezme tah nad místností (nad tvrdým stropem ho stráž sloučí do
 * ranní porady firmy, nebo ho zahodí stráž zavřeného subjektu), úsudek visí bez oznámení. Naslepo se nic nepošle.
 *
 * Čeká, dokud se zpráva od zastavení nezměnila: událost {@see ResendBlocked} nese její verzi, každá změna zprávy
 * (nový pokus, stažení úsudkem, pozdní doručenka) verzi posune a úsudek tím uzavře. Čte ve firmě
 * z `CompanyContext::run()` volajícího.
 */
final readonly class ResendJudgments
{
    /** Kód odmítnutí, když nad zprávou úsudek nečeká (už rozhodnutý, nebo se zpráva mezitím změnila). */
    public const string NOT_PENDING = 'judgment_not_pending';

    public const string NOT_PENDING_REASON = 'Nad touhle zprávou úsudek nečeká: už je rozhodnutý, nebo se zpráva mezitím změnila.';

    /** Přeověření, které úsudek zakládá: zákazník po zprávě napsal (jméno přeověření v registru). */
    private const string CUSTOMER_WROTE = 'customer_wrote';

    public function __construct(private EventLog $log, private Rechecks $rechecks, private MessageOrigins $origins) {}

    /** Kód přeověření, které nový pokus zprávy zamčené volajícím zastaví a nechá na úsudku, nebo `null`. */
    public function blocking(RoomMessage $message): ?string
    {
        $rechecked = $message->initiated_by !== null && $this->origins->of($message->initiated_by)->rechecked();

        return $message->status === OutboundStatus::Unknown && $rechecked && ! $this->rechecks->get(self::CUSTOMER_WROTE)->stillValid($message)
            ? self::CUSTOMER_WROTE
            : null;
    }

    /**
     * Schválená karta úsudku nad zprávou zamčenou volajícím; když úsudek nečeká, akci odmítne.
     *
     * @throws Rejection
     */
    public function requirePending(RoomMessage $message): string
    {
        return $this->pendingProposal($message) ?? throw new Rejection(self::NOT_PENDING, self::NOT_PENDING_REASON);
    }

    /** Zapíše, že nový pokus ke schválené kartě `$proposalId` čeká na úsudek; zpráva se nemění. */
    public function block(ActionContext $context, RoomMessage $message, string $proposalId, string $reason): void
    {
        $context->record(ResendBlocked::class, $message->id, [
            'room_id' => $message->room_id,
            'proposal_id' => $proposalId,
            'reason' => $reason,
            'version' => $message->version,
        ]);
    }

    /** Schválená karta, ke které úsudek nad zprávou ještě čeká, nebo `null`. */
    public function pendingProposal(RoomMessage $message): ?string
    {
        $blocked = $this->pending([$message])[$message->id] ?? null;
        $proposalId = $blocked?->payload['proposal_id'] ?? null;

        return is_string($proposalId) ? $proposalId : null;
    }

    /**
     * Zprávy místnosti `$roomId`, nad kterými úsudek čeká, od nejstarší, nejvýš `$limit`, každá s událostí zastavení.
     *
     * @return list<array{message: RoomMessage, blocked: StoredEvent}>
     */
    public function inRoom(string $roomId, int $limit): array
    {
        $messages = array_values(RoomMessage::query()
            ->where('room_id', $roomId)
            ->where('direction', MessageDirection::Outbound)
            ->where('status', OutboundStatus::Unknown)
            ->orderBy('created_at')->orderBy('id')
            ->get()->all());
        $pending = $this->pending($messages);
        $waiting = array_values(array_filter($messages, fn (RoomMessage $message) => isset($pending[$message->id])));

        return array_map(fn (RoomMessage $message) => ['message' => $message, 'blocked' => $pending[$message->id]], array_slice($waiting, 0, $limit));
    }

    /**
     * Poslední zastavení každé zprávy, která se od něj nezměnila.
     *
     * @param  list<RoomMessage>  $messages
     * @return array<string, StoredEvent> podle ID zprávy
     */
    private function pending(array $messages): array
    {
        $blocked = $this->log->latestOf(ResendBlocked::class, array_map(fn (RoomMessage $message) => $message->id, $messages));
        $pending = [];
        foreach ($messages as $message) {
            $event = $blocked[$message->id] ?? null;
            if ($event !== null && ($event->payload['version'] ?? null) === $message->version) {
                $pending[$message->id] = $event;
            }
        }

        return $pending;
    }
}
