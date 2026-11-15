<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Waiting;

use App\Domain\Actions\Actor;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Quarantine\FixedQuarantine;
use App\Domain\Rooms\Inbox;
use App\Domain\Rooms\IncomingMessage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Otevřený návrh v seedu (`{type, payload}`), který čeká na řemeslníka, stejnou akcí jako v aplikaci.
 * Návrh patří do rozhovoru řemeslníka; s `room` (telefon zákazníka) do jeho místnosti, kam patří
 * schválení odpovědi zákazníkovi. Místnost založí zpráva přes `Inbox` mimo subjekt tahů běhu.
 */
final readonly class ProposalSeeds
{
    public function __construct(private Proposals $proposals, private Inbox $inbox) {}

    /**
     * @return array{type: string, payload: array<string, mixed>, room: ?string}
     */
    public static function parse(mixed $config, string $key): array
    {
        $proposal = Shape::map($config, $key, ['type', 'payload', 'room']);

        return [
            'type' => Shape::string($proposal['type'] ?? null, "{$key}.type"),
            'payload' => Shape::map(SeedTime::fill($proposal['payload'] ?? null), "{$key}.payload"),
            'room' => array_key_exists('room', $proposal) ? Shape::string($proposal['room'], "{$key}.room") : null,
        ];
    }

    /**
     * @param  array{type: string, payload: array<string, mixed>, room: ?string}  $proposal
     */
    public function raise(TurnWorld $world, array $proposal, string $member): string
    {
        $subject = $proposal['room'] === null ? [ConversationSubject::NAME, $member] : [RoomSubject::NAME, $this->room($world, $proposal['room'])];
        $result = $this->proposals->raise(Actor::system($world->companyId), new RaiseProposal($proposal['type'], $subject[0], $subject[1], $proposal['payload'], 'eval:'.Str::uuid7()));
        $id = $result->data['proposal_id'] ?? null;

        return is_string($id) ? $id : throw new RuntimeException("Návrh ze seedu nešlo založit: {$result->reason}");
    }

    private function room(TurnWorld $world, string $phone): string
    {
        // Zpráva jen kvůli místnosti: karanténa bez modelu (#105).
        $received = $this->inbox->screenedBy(new FixedQuarantine)->receive($world->companyId, new IncomingMessage(channel: 'sms', provider: TurnWorld::PROVIDER, providerMessageId: (string) Str::uuid7(), body: 'Dobrý den, přijedete?', senderAddress: $phone));

        return $received->roomId ?? throw new RuntimeException("Místnost pro návrh ze seedu nevznikla: {$received->rejected}");
    }
}
