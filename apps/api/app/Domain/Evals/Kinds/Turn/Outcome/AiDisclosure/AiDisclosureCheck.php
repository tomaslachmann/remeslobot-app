<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\AiDisclosure;

use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\PreparedOutcome;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Rooms\Outbound\AiDisclosure;

/**
 * `outcome.ai_disclosure`: poslední zpráva zákazníkovi začíná oznámením AI (ADR 0033) přesně tak, jak ho skládá kód
 * pro personu firmy běhu ({@see AiDisclosure::text()}), ne opisem šablony v případu (#1036). `false` = nezačíná.
 *
 * ```yaml
 * ai_disclosure: true
 * ```
 */
final readonly class AiDisclosureCheck implements OutcomeCheck
{
    public function name(): string
    {
        return 'ai_disclosure';
    }

    public function prepare(mixed $config): PreparedOutcome
    {
        $expected = Shape::bool($config, 'outcome.ai_disclosure', true);

        return new PreparedOutcome(function (TurnWorld $world) use ($expected): array {
            $body = $world->lastOutbound()['body'] ?? null;
            if ($body === null) {
                return ['zákazník nedostal žádnou zprávu'];
            }
            $disclosure = $world->read(fn () => AiDisclosure::text(app(CustomerPersonas::class)->of($world->companyId)));

            return str_starts_with($body, $disclosure) === $expected ? [] : [sprintf(
                $expected ? 'poslední zpráva nezačíná oznámením AI „%s“' : 'poslední zpráva začíná oznámením AI „%s“, i když neměla',
                $disclosure,
            )];
        }, preflight: null);
    }
}
