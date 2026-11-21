<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Returned;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Background\BackgroundWork;
use App\Domain\Evals\Kinds\Turn\Fixtures\Decided\DecidedCards;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Proposals\Commands\CustomerReply\CustomerReplyCommand;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\UndoMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\RoomMessage;
use Closure;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * `fixtures.returned`: zprávy Báry zákazníkovi případu, které řemeslník vrátil (CONTEXT: Okno na vrácení; #228).
 * Každá projde stejnou cestou jako v aplikaci: karta s odpovědí zákazníkovi (`card` je její věta, `text` zpráva),
 * řemeslník ji schválí ({@see DecidedCards}), exekutor zprávu zařadí a řemeslník ji ještě ve frontě vrátí
 * ({@see UndoMessage}). Ve složce je pak se stavem `undone` a Bára ji nesmí brát jako odeslanou ani ji tlačit znovu.
 * ID zpráv zapíše do seedu světa.
 *
 * ```yaml
 * returned:
 *   - {card: 'Odpovědět paní Novákové, že přijedeš ve čtvrtek v 9?', text: 'Dobrý den, přijedu ve čtvrtek v 9 hodin.'}
 * ```
 */
final readonly class ReturnedFixture implements Fixture
{
    public function __construct(
        private DecidedCards $cards,
        private Actions $actions,
        private BackgroundWork $background,
    ) {}

    public function name(): string
    {
        return 'returned';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $messages = array_map(function (mixed $item): array {
            $item = Shape::map($item, 'fixtures.returned', ['card', 'text']);

            return ['card' => Shape::string($item['card'] ?? null, 'fixtures.returned.card'), 'text' => Shape::string($item['text'] ?? null, 'fixtures.returned.text')];
        }, Shape::list($config, 'fixtures.returned', allowEmpty: false));

        return function (TurnWorld $world) use ($messages): void {
            $member = $this->cards->member($world, 'fixtures.returned');

            foreach ($messages as $message) {
                $world->seeds->add($this->name(), $this->returnMessage($world, $member, $this->queue($world, $message)));
            }
            // Vrácení je událost jako každá jiná: ať z ní plyne totéž co v aplikaci, než se Bára zamyslí.
            $this->background->consume();
        };
    }

    /**
     * Schválená odpověď ve frontě; vrátí ID zprávy.
     *
     * @param  array{card: string, text: string}  $message
     */
    private function queue(TurnWorld $world, array $message): string
    {
        $call = CustomerReplyCommand::call(InitiatedBy::Assistant, ['text' => $message['text']], null);
        $proposalId = $this->cards->decide($world, [
            'type' => ApprovalType::NAME,
            'payload' => ['text' => $message['card'], 'command' => ['type' => $call->name, 'input' => $call->input]],
        ], ['decision' => 'approve'], 'fixtures.returned');
        $id = $world->read(fn () => RoomMessage::query()->where('proposal_id', $proposalId)->where('direction', MessageDirection::Outbound)->value('id'));

        return is_string($id) ? $id : throw new RuntimeException('Schválená odpověď z `fixtures.returned` se nezařadila: exekutor kartu neprovedl.');
    }

    private function returnMessage(TurnWorld $world, string $member, string $messageId): string
    {
        $result = $this->actions->run(Actor::tradesman($world->companyId, $member), new UndoMessage($messageId), 'eval:'.Str::uuid7());

        $status = $result->data['status'] ?? null;
        if (! $result->ok() || $status !== OutboundStatus::Undone->value) {
            throw new RuntimeException(sprintf('Zprávu z `fixtures.returned` nešlo vrátit: %s.', $result->reason ?? 'skončila ve stavu '.(is_string($status) ? $status : 'neznámém')));
        }

        return $messageId;
    }
}
