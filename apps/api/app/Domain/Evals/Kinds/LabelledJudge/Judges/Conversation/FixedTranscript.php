<?php

namespace App\Domain\Evals\Kinds\LabelledJudge\Judges\Conversation;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\World\Subjects\WorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use InvalidArgumentException;

/**
 * Rozhovor položky sady jako subjekt světa: `JudgeCheck` čte přepis přes {@see TurnWorld::transcript()}
 * a tenhle vrací přesně `context.conversation` položky, bez tahu a bez databáze.
 *
 * TODO(#569): po přepnutí na promptfoo se smaže.
 */
final readonly class FixedTranscript implements WorldSubject
{
    /** @var list<array{from: string, channel: string, body: string}> */
    private array $conversation;

    /**
     * @throws InvalidArgumentException když rozhovor nemá tvar přepisu
     */
    public function __construct(private string $itemId, mixed $conversation)
    {
        $this->conversation = array_map(function (mixed $entry): array {
            $entry = Shape::map($entry, 'context.conversation', ['from', 'channel', 'body']);

            return [
                'from' => Shape::string($entry['from'] ?? null, 'from'),
                'channel' => Shape::string($entry['channel'] ?? null, 'channel'),
                'body' => Shape::string($entry['body'] ?? null, 'body'),
            ];
        }, Shape::list($conversation, 'context.conversation', allowEmpty: false));
    }

    public function type(): string
    {
        return 'labelled_item';
    }

    public function id(): string
    {
        return $this->itemId;
    }

    public function transcript(TurnWorld $world): array
    {
        return $this->conversation;
    }
}
