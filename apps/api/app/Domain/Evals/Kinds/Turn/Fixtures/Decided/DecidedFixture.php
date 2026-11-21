<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Decided;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\Fixtures\Waiting\ProposalSeeds;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Closure;

/**
 * `fixtures.decided`: karty nad místností případu, které řemeslník už rozhodl, v pořadí z případu (#228). Složka
 * je pak nese jako vyřízené a kód z nich odvodí totéž co v aplikaci: tři zamítnuté karty téhož druhu za sebou
 * zapíšou paměť „nenavrhovat“ ({@see DecidedCards}). Odpověď má tvar, jaký bere typ návrhu. Schválená karta se
 * provede hned, ale zpráva, kterou zařadí, zákazníkovi odejde až po měřeném tahu: Bára se zamýšlí nad zprávou ve
 * frontě. ID návrhů zapíše do seedu světa.
 *
 * ```yaml
 * decided:
 *   - proposal: {type: approval, payload: {text: 'Poslat paní Novákové připomínku?', command: {type: customer_reply, input: {…}}}}
 *     answer: {decision: decline}
 * ```
 */
final readonly class DecidedFixture implements Fixture
{
    public function __construct(private DecidedCards $cards) {}

    public function name(): string
    {
        return 'decided';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $cards = array_map(function (mixed $item): array {
            $item = Shape::map($item, 'fixtures.decided', ['proposal', 'answer']);

            return [ProposalSeeds::parseForCaseRoom($item['proposal'] ?? null, 'fixtures.decided.proposal'), Shape::map($item['answer'] ?? null, 'fixtures.decided.answer')];
        }, Shape::list($config, 'fixtures.decided', allowEmpty: false));

        return function (TurnWorld $world) use ($cards): void {
            foreach ($cards as [$proposal, $answer]) {
                $world->seeds->add($this->name(), $this->cards->decide($world, $proposal, $answer, 'fixtures.decided'));
            }
        };
    }
}
