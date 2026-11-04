<?php

namespace App\Domain\Evals\Kinds\Turn;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Evals\Cases\CaseFile;
use App\Domain\Evals\Cases\CaseKind;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Customer\CustomerPersona;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixtures;
use App\Domain\Evals\Kinds\Turn\Outcome\OutcomeChecks;
use App\Domain\Evals\Kinds\Turn\Trajectory\Trajectory;
use InvalidArgumentException;

/**
 * Druh `turn`: tah parťáka nad seedovanou databází (návrh §6.1, sada „Tah parťáka (outcome)“).
 * Případ říká firmu a seed (`fixtures`), režim, volitelně simulovaného zákazníka (`customer`),
 * očekávanou trajektorii volání (`trajectory`) a koncový stav (`outcome`: databáze, poslední
 * zpráva zákazníkovi, soudce). Tvar popisuje `evals/README.md`.
 */
final readonly class TurnKind implements CaseKind
{
    public function __construct(
        private Fixtures $fixtures,
        private OutcomeChecks $outcome,
        private TurnPlay $play,
    ) {}

    public function name(): string
    {
        return 'turn';
    }

    public function parse(CaseFile $file): EvalCase
    {
        $file->assertKeys(['mode', 'company', 'fixtures', 'customer', 'trajectory', 'outcome']);
        $data = $file->data;
        $mode = Shape::optionalString($data['mode'] ?? null, 'mode', AssistantMode::Customer->value);

        if (! array_key_exists('fixtures', $data) || ! array_key_exists('outcome', $data)) {
            throw new InvalidArgumentException('Případ `turn` potřebuje `fixtures` a `outcome`.');
        }

        $fixtures = $this->fixtures->prepare($data['fixtures']);
        $trajectory = Trajectory::fromValue($data['trajectory'] ?? null);
        // `prepare` už ověřil, že `fixtures` jsou mapa druhů seedu.
        $trajectory->assertSeeded((array) $data['fixtures']);

        return new TurnCase(
            id: $file->id(),
            mode: AssistantMode::tryFrom($mode) ?? throw new InvalidArgumentException("Neznámý `mode` „{$mode}“."),
            company: Shape::string($data['company'] ?? null, 'company'),
            fixtures: $fixtures,
            customer: ($data['customer'] ?? null) === null ? null : CustomerPersona::fromValue($data['customer']),
            trajectory: $trajectory,
            outcome: $this->outcome->prepare($data['outcome']),
            play: $this->play,
        );
    }
}
