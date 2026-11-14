<?php

namespace App\Domain\Assistant\PhonePoc;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Internal\ToolCalls;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnState;
use App\Domain\Assistant\Internal\TurnStepRecord;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\Room\RoomTurnSubject;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Rooms\Channels\Phone\PhoneChannel;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Phone\RecordSpokenReply;
use App\Domain\Rooms\ReceivedMessage;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Spike #1006 (dočasné, do `main` nepatří): hovor, ve kterém přemýšlí model hlasové vrstvy (Realtime)
 * a naše nástroje volá přes backend. Brána nástrojů i nástroje potřebují tah, proto každá promluva
 * volajícího založí záznam tahu režimu `customer` nad místností volajícího, bez volání modelu. Volání
 * nástroje pak jde stejným kódem jako ve výloze ({@see ToolCalls::run()}): brána, rozhodnutí, akce pod
 * stropem verdiktu, kroky v deníku tahu a strop volání režimu na promluvu.
 *
 * Firma je z konfigurace endpointu a zákazník z místnosti volajícího (číslo z hovoru přes
 * {@see Inbox::receive()}), nikdy z argumentů modelu.
 */
final readonly class PhoneCalls
{
    /** Falešný poskytovatel: zprávy hovoru nepřišly od skutečného operátora. */
    public const string PROVIDER = 'voice-poc';

    /** Záznam začátku hovoru z kódu, ne slova volajícího: místnost musí existovat dřív, než volající promluví. */
    public const string CALL_STARTED = '[začátek hovoru]';

    private const int STATE_HOURS = 6;

    public function __construct(
        private Inbox $inbox,
        private TurnJournal $journal,
        private TurnContext $context,
        private TurnSubjects $subjects,
        private TurnModes $modes,
        private ToolCalls $calls,
        private PhoneCallBrief $brief,
        private Actions $actions,
    ) {}

    /**
     * Začátek hovoru: místnost volajícího a první tah. Vrátí instrukce a nástroje pro model hlasové vrstvy.
     *
     * @return array{room_id: string, instructions: string, tools: list<array<string, mixed>>}
     */
    public function open(string $companyId, string $callId, ?string $from): array
    {
        $received = $this->receive($companyId, $callId, 0, self::CALL_STARTED, $from);
        $this->remember($callId, ['room_id' => $received->roomId, 'person_id' => $received->senderPersonId, 'from' => $from]);
        $turn = $this->next($companyId, (string) $received->roomId, (string) $received->messageId);
        $inputs = new TurnInputs([new TurnInput($turn->lastInputId, (new PhoneChannel)->name(), self::CALL_STARTED, CarbonImmutable::now())], $received->senderPersonId);

        return ['room_id' => $turn->subjectId, ...$this->brief->of($turn, $this->subjects->get(RoomTurnSubject::NAME), $inputs)];
    }

    /** Promluva volajícího: zpráva kanálu `phone` v jeho místnosti a nový tah nad ní. */
    public function heard(string $companyId, string $callId, int $seq, string $text): string
    {
        $state = $this->state($callId);
        $received = $this->receive($companyId, $callId, $seq, $text, $state['from']);
        $this->next($companyId, (string) $received->roomId, (string) $received->messageId);

        return (string) $received->messageId;
    }

    /**
     * Volání nástroje od modelu hlasové vrstvy pod bránou nástrojů, jako v tahu výlohy.
     *
     * @return array{text: string, is_error: bool, decision: ?string, turn_id: string}
     */
    public function tool(string $companyId, string $callId, string $toolCallId, string $name, string $inputJson): array
    {
        $turn = $this->running($companyId, $callId);

        if (! $this->brief->offered($name)) {
            return ['text' => "Nástroj {$name} v hovoru nemáš. Pokračuj bez něj.", 'is_error' => true, 'decision' => null, 'turn_id' => $turn->id];
        }
        // „Krok“ v klíči idempotence: pořadí kroku, který rozhodnutí brány dostane.
        $replySeq = 1 + (int) CompanyContext::run($companyId, fn () => TurnStepRecord::query()->where('turn_id', $turn->id)->max('seq'));
        [$results] = $this->calls->run($turn, $this->modes->of($turn->mode), $replySeq, [new ToolCall($toolCallId, $name, $inputJson)], $this->journal->steps($turn));

        return [
            'text' => $results[0]->content,
            'is_error' => $results[0]->isError,
            'decision' => $this->journal->steps($turn)->verdict($replySeq, 0)?->decision,
            'turn_id' => $turn->id,
        ];
    }

    /** Věta, kterou Bára v hovoru vyslovila: odchozí zpráva kanálu `phone`, žádný transport. */
    public function said(string $companyId, string $callId, int $seq, string $text): string
    {
        $turn = $this->running($companyId, $callId);
        $result = $this->actions->run(Actor::system($companyId), new RecordSpokenReply($turn->subjectId, $turn->lastInputId, $text, "call:{$callId}:said:{$seq}"));

        return $result->ok() ? (string) $result->data['message_id'] : throw new RuntimeException("Větu hovoru se nepodařilo zapsat: {$result->reason}");
    }

    public function end(string $companyId, string $callId): void
    {
        $state = Cache::get(self::key($callId));

        if (is_array($state)) {
            $this->finishRunning($companyId, (string) $state['room_id']);
            Cache::forget(self::key($callId));
        }
    }

    private function receive(string $companyId, string $callId, int $seq, string $text, ?string $from): ReceivedMessage
    {
        $received = $this->inbox->receive($companyId, new IncomingMessage(
            channel: (new PhoneChannel)->name(),
            provider: self::PROVIDER,
            providerMessageId: "{$callId}:{$seq}",
            body: $text,
            senderAddress: $from,
            conversationKey: $callId,
        ));

        return $received->roomId !== null ? $received : throw new RuntimeException('Inbox zprávu hovoru nepřijal: '.($received->reason ?? $received->excludedBy ?? 'bez důvodu'));
    }

    /** Ukončí tah předchozí promluvy a založí tah nad vstupem `$inputId`. */
    private function next(string $companyId, string $roomId, string $inputId): AssistantTurn
    {
        $previous = $this->finishRunning($companyId, $roomId);

        return $this->journal->start($companyId, AssistantMode::Customer, RoomTurnSubject::NAME, $roomId, $previous?->lastInputId, $inputId, $this->context->agentVersion(AssistantMode::Customer))
            ?? throw new RuntimeException("V místnosti {$roomId} mezitím začal jiný tah.");
    }

    private function finishRunning(string $companyId, string $roomId): ?AssistantTurn
    {
        $running = $this->journal->running($companyId, RoomTurnSubject::NAME, $roomId);

        if ($running !== null) {
            $this->journal->finish($running, TurnState::Done);
        }

        return $running;
    }

    private function running(string $companyId, string $callId): AssistantTurn
    {
        return $this->journal->running($companyId, RoomTurnSubject::NAME, $this->state($callId)['room_id'])
            ?? throw new RuntimeException("Hovor {$callId} nemá běžící tah.");
    }

    /**
     * @return array{room_id: string, person_id: ?string, from: ?string}
     */
    private function state(string $callId): array
    {
        $state = Cache::get(self::key($callId));

        return is_array($state) ? $state : throw new RuntimeException("Hovor {$callId} nezačal přes /calls.");
    }

    /**
     * @param  array{room_id: ?string, person_id: ?string, from: ?string}  $state
     */
    private function remember(string $callId, array $state): void
    {
        Cache::put(self::key($callId), $state, now()->addHours(self::STATE_HOURS));
    }

    private static function key(string $callId): string
    {
        return 'phone-poc:'.hash('sha256', $callId);
    }
}
