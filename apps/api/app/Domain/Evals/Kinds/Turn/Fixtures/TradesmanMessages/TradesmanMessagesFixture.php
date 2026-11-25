<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\TradesmanMessages;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\Kinds\FileUser\ConversationFileRetention;
use App\Domain\Conversation\Kinds\FileUser\FileUserKind;
use App\Domain\Costs\Actions\RecordCost;
use App\Domain\Costs\CostOrigin;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\Subjects\Conversation\ConversationWorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Files\FileRejected;
use App\Domain\Files\Files;
use App\Support\Tenancy\UserContext;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Zprávy řemeslníka z `fixtures.member` v pořadí, v jakém přišly (#219).
 * Text je řetězec, `photo` má PNG v base64 a text. `seed_cost` připraví už zapsaný náklad pro doložení (#1461).
 * Příklad a význam polí jsou v `evals/README.md`.
 */
final readonly class TradesmanMessagesFixture implements Fixture
{
    public function __construct(private Conversation $conversation, private Actions $actions, private Files $files) {}

    public function name(): string
    {
        return 'tradesman_messages';
    }

    public function opensConversation(): bool
    {
        return true;
    }

    public function prepare(mixed $config): Closure
    {
        $messages = array_map($this->prepareEntry(...), Shape::list($config, 'fixtures.tradesman_messages', allowEmpty: false));

        return function (TurnWorld $world) use ($messages): void {
            $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.tradesman_messages` potřebují řemeslníka z `fixtures.member`.');
            foreach ($messages as $message) {
                $message($world, $member);
            }
            $world->open(new ConversationWorldSubject($member));
        };
    }

    /** @return Closure(TurnWorld, string): void */
    private function prepareEntry(mixed $value): Closure
    {
        if (is_string($value)) {
            $text = Shape::string($value, 'fixtures.tradesman_messages');

            return function (TurnWorld $world, string $member) use ($text): void {
                $this->write($world, $member, 'text_user', ['text' => $text]);
            };
        }
        $entry = Shape::map($value, 'fixtures.tradesman_messages', ['seed_cost', 'photo']);
        if (count($entry) !== 1) {
            throw new InvalidArgumentException('Položka tradesman_messages má obsahovat text, seed_cost nebo photo.');
        }

        return array_key_exists('seed_cost', $entry)
            ? $this->prepareCost($entry['seed_cost'])
            : $this->preparePhoto($entry['photo']);
    }

    /** @return Closure(TurnWorld, string): void */
    private function prepareCost(mixed $value): Closure
    {
        $prefix = 'fixtures.tradesman_messages.seed_cost';
        $fields = Shape::map($value, $prefix, ['job', 'total', 'currency', 'description']);
        $job = Shape::int($fields['job'] ?? null, $prefix.'.job', 0);
        $total = Shape::int($fields['total'] ?? null, $prefix.'.total', 1) ?? throw Shape::invalid($prefix.'.total', null, 'kladné celé číslo');
        $currency = Shape::string($fields['currency'] ?? null, $prefix.'.currency');
        $description = Shape::string($fields['description'] ?? null, $prefix.'.description');

        return function (TurnWorld $world, string $member) use ($job, $total, $currency, $description): void {
            $jobId = $job === null ? null : ($world->seeds->id('jobs', $job) ?? throw new RuntimeException('Pro seed_cost neexistuje zadaná zakázka.'));
            $result = $this->actions->run(Actor::tradesman($world->companyId, $member), new RecordCost(
                CostOrigin::Spoken, null, $jobId, null, null, $total, $currency, null, [], $description,
            ));
            if (! $result->ok()) {
                throw new RuntimeException("Seed nákladu selhal: {$result->reason}");
            }
        };
    }

    /** @return Closure(TurnWorld, string): void */
    private function preparePhoto(mixed $value): Closure
    {
        $prefix = 'fixtures.tradesman_messages.photo';
        $photo = Shape::map($value, $prefix, ['png', 'text']);
        $png = base64_decode(Shape::string($photo['png'] ?? null, $prefix.'.png'), strict: true);
        if ($png === false || ! str_starts_with($png, "\x89PNG\r\n\x1a\n")) {
            throw new InvalidArgumentException("{$prefix}.png potřebuje PNG v base64.");
        }
        $text = Shape::string($photo['text'] ?? null, $prefix.'.text');

        return function (TurnWorld $world, string $member) use ($png, $text): void {
            $stream = fopen('php://temp', 'w+b');
            if ($stream === false) {
                throw new RuntimeException('Obrázek pro seed rozhovoru nejde otevřít.');
            }
            try {
                fwrite($stream, $png);
                rewind($stream);
                $id = $this->files->storeTrusted(Actor::system($world->companyId), $stream, 'company', $world->companyId, ConversationFileRetention::NAME);
            } catch (FileRejected $failure) {
                throw new RuntimeException('Syntetickou fotku nešlo uložit.', previous: $failure);
            } finally {
                fclose($stream);
            }
            $this->write($world, $member, FileUserKind::NAME, [FileUserKind::FILE => $id, 'text' => $text]);
        };
    }

    /** @param  array<string, string>  $body */
    private function write(TurnWorld $world, string $member, string $kind, array $body): void
    {
        try {
            $result = UserContext::run($member, fn (): Result => $this->conversation->append(
                Actor::tradesman($world->companyId, $member),
                new AppendEntry((string) Str::uuid7(), $member, $kind, $body),
            ));
        } catch (Rejection $rejected) {
            throw new RuntimeException("Zprávu řemeslníka z `fixtures.tradesman_messages` nešlo zapsat: {$rejected->getMessage()}", previous: $rejected);
        }
        if (! $result->ok()) {
            throw new RuntimeException("Zprávu řemeslníka z `fixtures.tradesman_messages` nešlo zapsat: {$result->reason}");
        }
    }
}
