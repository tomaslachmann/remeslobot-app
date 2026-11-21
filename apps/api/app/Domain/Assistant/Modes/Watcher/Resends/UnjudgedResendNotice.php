<?php

namespace App\Domain\Assistant\Modes\Watcher\Resends;

use App\Domain\Actions\Actor;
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
use App\Domain\Rooms\Outbound\Resend\ResendJudgments;

/**
 * Myšlení nad místností skončilo mlčením a úsudek nad „Poslat znovu?“ pořád čeká (#199, akceptační kritérium „bez
 * odpovědi modelu“): zpráva zůstane neodeslaná a řemeslník dostane oznámení, že čeká na jeho slovo. Nikdy se nepošle
 * naslepo. Platí pro zálohu (`no_decision`, vynucené `stay_silent`) i pro mlčení, které zvolil model: tah, který o
 * zprávě rozhodl, úsudek uzavřel ({@see ResendJudgments}) a oznámení nevznikne.
 *
 * Konzument logu nad `assistant.decision_recorded`, takže oznámení po pádu workeru nezmizí. Klíč je ze zastavení
 * zprávy: jedno oznámení na jedno zastavení, i když nad místností později mlčí další tah.
 */
final readonly class UnjudgedResendNotice implements Consumer
{
    public function __construct(private ResendJudgments $judgments, private Proposals $proposals, private AssistantPersonas $personas) {}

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
        foreach ($this->judgments->inRoom($payload['target_id'], limit: 20) as $waiting) {
            $message = $waiting['message'];
            $key = "resend:{$message->id}:{$waiting['blocked']->id}:unjudged";
            RaisedProposal::require(
                $this->proposals->raise(Actor::assistant($event->companyId), new RaiseProposal(NoticeType::NAME, RoomSubject::NAME, $message->room_id, ['text' => $this->text($event->companyId)], $key)),
                "Oznámení o neodeslané zprávě po úsudku ({$key})",
            );
        }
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
