<?php

namespace App\Domain\Rooms\Outbound\Dispatch;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Rooms\Channels\DispatchResult;
use App\Domain\Rooms\Channels\OutgoingMessage;
use App\Domain\Rooms\Channels\Transport;
use App\Domain\Rooms\Channels\Transports;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Actions\RecordDispatch;
use App\Domain\Rooms\Outbound\Actions\RecordLookup;
use App\Domain\Rooms\Outbound\MessageSteps;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\TradesmanQuestions;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Throwable;

/**
 * Dispečer odchozích zpráv (datový model §9.4), mimo transakci volajícího. Zralou zprávu ve
 * frontě vezme ({@see ClaimMessage}: tiché hodiny a přeověření těsně před odesláním), předá ji
 * odeslání kanálu ({@see Transport}) a zapíše výsledek. Kanál bez registrovaného odeslání
 * (e-mail do #38) nechá zprávu čekat ve frontě; podle kanálu se nevětví.
 *
 * Když poskytovatel neodpoví (i výjimka odeslání), zpráva je `unknown` a už se nikdy nepošle
 * naslepo: dohledá se u poskytovatele, nejvýš {@see self::LOOKUPS}× (jednou za běh plánovače),
 * a když ani to neukáže výsledek, řemeslník dostane „Poslat znovu?“ (rozhodnutí zakladatele
 * 3. 11. 2026, bod 5). Zpráva, která zůstala `dispatching` po pádu workeru, je `unknown` taky.
 * Moje rozhodnutí (implementace): tři dohledání po minutě a 5 minut na zaseknuté odesílání.
 */
final readonly class Dispatcher
{
    public const int LOOKUPS = 3;

    /** Déle než timeout jobu fronty: tak dlouho se zpráva rozumně odesílá. */
    public const int STALE_MINUTES = 5;

    public function __construct(
        private Actions $actions,
        private Transports $transports,
        private MessageSteps $steps,
        private TradesmanQuestions $questions,
    ) {}

    /**
     * Běh plánovače nad jednou zprávou: zralou ve frontě odešle, `dispatching` déle než
     * {@see self::STALE_MINUTES} minut (pád workeru) prohlásí za `unknown`, `unknown` dohledá.
     */
    public function run(string $companyId, string $messageId): void
    {
        [$message, $transport] = $this->load($companyId, $messageId);

        if ($message === null || $transport === null) {
            return;
        }
        match ($message->status) {
            OutboundStatus::Queued => $this->dispatch($message, $transport),
            OutboundStatus::Dispatching => $this->expire($message),
            OutboundStatus::Unknown => $this->lookUp($message, $transport),
            default => null,
        };
    }

    /**
     * Job po konci okna na vrácení: jen zprávu ve frontě. Zprávu, kterou zrovna odesílá
     * plánovač, nechá být, ať ji souběh neprohlásí za `unknown`.
     */
    public function dispatchQueued(string $companyId, string $messageId): void
    {
        [$message, $transport] = $this->load($companyId, $messageId);

        if ($message?->status === OutboundStatus::Queued && $transport !== null) {
            $this->dispatch($message, $transport);
        }
    }

    private function expire(RoomMessage $message): void
    {
        if ($message->updated_at !== null && $message->updated_at->lt(now()->subMinutes(self::STALE_MINUTES))) {
            $this->record($message, DispatchResult::unknown(), 'stale');
        }
    }

    private function dispatch(RoomMessage $message, Transport $transport): void
    {
        $claim = $this->actions->run(Actor::system($message->company_id), new ClaimMessage($message->id));

        if ($claim->data['outcome'] === 'withdrawn' && is_string($claim->data['reason'])) {
            $this->steps->withdrawn($message, $claim->invocationId, $claim->data['reason']);
        }
        if ($claim->data['outcome'] !== 'dispatching') {
            return;
        }

        try {
            $result = $transport->send($this->outgoing($message));
        } catch (Throwable $e) {
            report($e);
            $result = DispatchResult::unknown();
        }
        $this->record($message, $result, 'dispatched');
    }

    private function lookUp(RoomMessage $message, Transport $transport): void
    {
        try {
            $result = $transport->lookup($this->outgoing($message));
        } catch (Throwable $e) {
            report($e);
            $result = DispatchResult::unknown();
        }
        if ($result->status !== OutboundStatus::Unknown) {
            $this->record($message, $result, 'looked_up');

            return;
        }
        // Otázka dřív než poslední započtené dohledání: když se nezaloží, plánovač to zkusí znovu.
        if ($message->lookups + 1 >= self::LOOKUPS) {
            $this->questions->deliveryUnknown($message);
        }
        $this->actions->run(Actor::system($message->company_id), new RecordLookup($message->id, $message->attempt));
    }

    private function record(RoomMessage $message, DispatchResult $result, string $step): Result
    {
        $recorded = $this->actions->run(
            Actor::system($message->company_id),
            new RecordDispatch($message->id, $message->attempt, $result->status, $result->provider, $result->providerMessageId, $result->reason),
            "outbound:{$message->id}:{$message->attempt}:{$step}",
        );

        if ($recorded->ok() && $recorded->data['applied'] === true && $result->status === OutboundStatus::Sent) {
            $this->steps->sent($message, $recorded->invocationId);
        }

        return $recorded;
    }

    private function outgoing(RoomMessage $message): OutgoingMessage
    {
        $personId = CompanyContext::run($message->company_id, fn () => Room::query()->whereKey($message->room_id)->value('person_id'));

        return new OutgoingMessage(
            $message->company_id,
            $message->id,
            $message->room_id,
            is_string($personId) ? $personId : null,
            $message->body,
            "{$message->id}:{$message->attempt}",
        );
    }

    /**
     * @return array{RoomMessage|null, Transport|null}
     */
    private function load(string $companyId, string $messageId): array
    {
        $message = CompanyContext::run($companyId, fn () => RoomMessage::query()->find($messageId));

        return [$message, $message === null ? null : $this->transports->find($message->channel)];
    }
}
