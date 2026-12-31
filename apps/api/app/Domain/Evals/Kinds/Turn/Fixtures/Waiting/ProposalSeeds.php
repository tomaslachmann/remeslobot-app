<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Waiting;

use App\Domain\Actions\Actor;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\SeedTime;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Rooms\IncomingMessage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Otevřený návrh v seedu (`{type, payload}`), který čeká na řemeslníka, stejnou akcí jako v aplikaci.
 * Návrh patří do rozhovoru řemeslníka; s `room` (telefon zákazníka) do jeho místnosti, kam patří
 * schválení odpovědi zákazníkovi. Místnost založí zpráva seedu mimo subjekt tahů běhu
 * ({@see TurnWorld::receiveAside()}). Karta nad místností případu ({@see self::raiseInCaseRoom()}) žádnou zprávu
 * nepřidá: složka, nad kterou se měří rozhodnutí, má jen to, co případ napsal.
 */
final readonly class ProposalSeeds
{
    public function __construct(private Proposals $proposals) {}

    /**
     * @return array{type: string, payload: array<string, mixed>, room: ?string}
     */
    public static function parse(mixed $config, string $key): array
    {
        $proposal = Shape::map($config, $key, ['type', 'payload', 'room']);

        return [...self::content($proposal, $key), 'room' => array_key_exists('room', $proposal) ? Shape::string($proposal['room'], "{$key}.room") : null];
    }

    /**
     * Karta nad místností případu ({@see self::raiseInCaseRoom()}): jen typ a obsah, místnost se nevolí.
     *
     * @return array{type: string, payload: array<string, mixed>}
     */
    public static function parseForCaseRoom(mixed $config, string $key): array
    {
        return self::content(Shape::map($config, $key, ['type', 'payload']), $key);
    }

    /**
     * @param  array<string, mixed>  $proposal
     * @return array{type: string, payload: array<string, mixed>}
     */
    private static function content(array $proposal, string $key): array
    {
        return [
            'type' => Shape::string($proposal['type'] ?? null, "{$key}.type"),
            'payload' => Shape::map(SeedTime::fill($proposal['payload'] ?? null), "{$key}.payload"),
        ];
    }

    /**
     * @param  array{type: string, payload: array<string, mixed>, room: ?string}  $proposal
     */
    public function raise(TurnWorld $world, array $proposal, string $member): string
    {
        return $proposal['room'] === null
            ? $this->store($world, $proposal, ConversationSubject::NAME, $member)
            : $this->store($world, $proposal, RoomSubject::NAME, $this->room($world, $proposal['room']));
    }

    /**
     * Návrh nad místností případu (subjekt tahů, kterou otevřely `fixtures.messages`), bez další zprávy.
     * Případ nad rozhovorem řemeslníka místnost nemá: seed `$owner` (jméno pro hlášku) v něm skončí chybou.
     *
     * @param  array{type: string, payload: array<string, mixed>}  $proposal
     */
    public function raiseInCaseRoom(TurnWorld $world, array $proposal, string $owner): string
    {
        $roomId = $world->subject()->roomId() ?? throw new RuntimeException("`{$owner}` potřebují místnost zákazníka z `fixtures.messages`.");

        return $this->store($world, $proposal, RoomSubject::NAME, $roomId);
    }

    /**
     * @param  array{type: string, payload: array<string, mixed>}  $proposal
     */
    private function store(TurnWorld $world, array $proposal, string $subjectType, string $subjectId): string
    {
        $result = $this->proposals->raise(Actor::system($world->companyId), new RaiseProposal($proposal['type'], $subjectType, $subjectId, $proposal['payload'], 'eval:'.Str::uuid7(), about: About::noArea()));
        $id = $result->data['proposal_id'] ?? null;

        return is_string($id) ? $id : throw new RuntimeException("Návrh ze seedu nešlo založit: {$result->reason}");
    }

    private function room(TurnWorld $world, string $phone): string
    {
        $received = $world->receiveAside(new IncomingMessage(channel: 'sms', provider: TurnWorld::PROVIDER, providerMessageId: (string) Str::uuid7(), body: 'Dobrý den, přijedete?', senderAddress: $phone));

        return $received->roomId ?? throw new RuntimeException("Místnost pro návrh ze seedu nevznikla: {$received->rejected}");
    }
}
