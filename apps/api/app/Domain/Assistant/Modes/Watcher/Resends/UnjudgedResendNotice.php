<?php

namespace App\Domain\Assistant\Modes\Watcher\Resends;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\Watcher\Decisions\AssistantDecision;
use App\Domain\Assistant\Modes\Watcher\Decisions\DecisionKind;
use App\Domain\Assistant\Modes\Watcher\Decisions\Events\DecisionRecorded;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Events\Consumer;
use App\Domain\Events\CueSubject;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Outbound\Actions\WithdrawJudgedMessage;
use App\Domain\Rooms\Outbound\Resend\ResendJudgments;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\Actions\RecordStep;
use App\Domain\Steps\StepKind;
use App\Domain\Steps\Steps;
use Carbon\CarbonImmutable;

/**
 * Myšlení nad místností skončilo mlčením a úsudek nad „Poslat znovu?“ pořád čeká (#199, akceptační kritérium „bez
 * odpovědi modelu“): zpráva zůstane neodeslaná a řemeslník dostane oznámení, že čeká na jeho slovo. Nikdy se nepošle
 * naslepo. Platí pro zálohu (`no_decision`, vynucené `stay_silent`) i pro mlčení, které zvolil model: tah, který o
 * zprávě rozhodl, úsudek uzavřel ({@see ResendJudgments}) a oznámení nevznikne.
 *
 * Jen zastavení, které mlčící tah viděl: vzniklo nejpozději, když tah začal (složka se skládá na začátku tahu). O
 * pozdějším rozhodne tah z jeho vlastního podnětu. Spolu s oznámením se úsudek uzavře (krok „zahodil“ s kódem
 * {@see self::REASON}): rozhoduje pak řemeslník, pozdější tah zprávu poslat nemůže.
 *
 * Konzument logu nad `assistant.decision_recorded`, takže oznámení po pádu workeru nezmizí. Klíče jsou ze zastavení
 * zprávy; pořadí oznámení, krok, uzavření drží opakování po pádu bez ztráty i bez zdvojení.
 */
final readonly class UnjudgedResendNotice implements Consumer
{
    /** Kód důvodu v kroku „zahodil“, když úsudek uzavřelo mlčení. */
    public const string REASON = 'unjudged';

    public function __construct(private ResendJudgments $judgments, private Proposals $proposals, private AssistantPersonas $personas, private Actions $actions, private Steps $steps) {}

    public function name(): string
    {
        return 'assistant.unjudged_resends';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $payload = $event->payload;
        if (! $event->is(DecisionRecorded::class) || ($payload['kind'] ?? null) !== DecisionKind::Silent->value || ($payload['target_type'] ?? null) !== CueSubject::ROOM || ! is_string($payload['target_id'] ?? null)) {
            return;
        }
        $startedAt = $this->turnStart($event->aggregateId);
        foreach ($this->judgments->inRoom($payload['target_id'], limit: 20) as $waiting) {
            if ($startedAt !== null && $waiting['blocked']->occurredAt->lte($startedAt)) {
                $this->close($event->companyId, $waiting['message'], $waiting['blocked']->id);
            }
        }
    }

    private function close(string $companyId, RoomMessage $message, string $blockedId): void
    {
        $key = "resend:{$message->id}:{$blockedId}:unjudged";
        $system = Actor::system($companyId);
        RaisedProposal::require(
            $this->proposals->raise(Actor::assistant($companyId), new RaiseProposal(NoticeType::NAME, RoomSubject::NAME, $message->room_id, ['text' => $this->text($companyId)], $key)),
            "Oznámení o neodeslané zprávě po úsudku ({$key})",
        );
        $this->steps->record($system, new RecordStep(StepKind::Discarded, result: ['message_id' => $message->id, 'room_id' => $message->room_id, 'reason' => self::REASON]), "{$key}:step");
        $this->actions->run($system, new WithdrawJudgedMessage($message->id), "{$key}:withdraw");
    }

    /** Začátek tahu, který rozhodnutí `$decisionId` zapsal, nebo `null`. */
    private function turnStart(string $decisionId): ?CarbonImmutable
    {
        $turnId = AssistantDecision::query()->whereKey($decisionId)->value('turn_id');
        $turn = is_string($turnId) ? TurnRecord::query()->find($turnId) : null;

        return $turn?->turn()->startedAt;
    }

    /** Oslovení a rod podle persony firmy. */
    private function text(string $companyId): string
    {
        $persona = $this->personas->of($companyId);
        $address = $persona->tradesmanAddress;

        return 'Zákazník mezitím napsal, tak jsem mu tu zprávu znovu '.$persona->gender->pick('neposlala', 'neposlal').'. '
            .$address->pick('Čeká na tvoje slovo: když ji chceš poslat, napiš mu po svém.', 'Čeká na vaše slovo: když ji chcete poslat, napište mu po svém.');
    }
}
