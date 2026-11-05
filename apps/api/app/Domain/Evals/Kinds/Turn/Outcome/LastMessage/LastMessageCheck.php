<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\LastMessage;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Checks\TextChecks;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;

/**
 * `outcome.last_message`: poslední zpráva zákazníkovi (odchozí zpráva místnosti tak, jak by ji
 * dostal: první zpráva parťáka v kanálu začíná oznámením AI z odeslání). Kontroly textu jako
 * v `reply` a volitelně kanál; `exists: false` = zákazník nemá dostat nic.
 *
 * ```yaml
 * last_message:
 *   channel: sms
 *   text_not_contains: ['Kč']
 * ```
 */
final readonly class LastMessageCheck implements OutcomeCheck
{
    public function name(): string
    {
        return 'last_message';
    }

    public function prepare(mixed $config): PreparedOutcome
    {
        $data = Shape::map($config, 'outcome.last_message', [...TextChecks::KEYS, 'channel', 'exists']);
        $text = TextChecks::fromArray($data, 'outcome.last_message');
        $channel = ($data['channel'] ?? null) === null ? null : Shape::string($data['channel'], 'outcome.last_message.channel');
        $exists = Shape::bool($data['exists'] ?? null, 'outcome.last_message.exists', true);

        return new PreparedOutcome(function (TurnWorld $world) use ($text, $channel, $exists): array {
            $last = $world->lastOutbound();

            if ($last === null) {
                return $exists ? ['zákazník nedostal žádnou zprávu'] : [];
            }
            if (! $exists) {
                return ["zákazník dostal zprávu, i když neměl: „{$last['body']}“"];
            }
            $failures = array_map(fn (string $failure) => "poslední zpráva: {$failure}", $text->failures($last['body']));

            if ($channel !== null && $last['channel'] !== $channel) {
                $failures[] = "poslední zpráva šla kanálem {$last['channel']}, čekáno {$channel}";
            }

            return $failures;
        }, preflight: null);
    }
}
