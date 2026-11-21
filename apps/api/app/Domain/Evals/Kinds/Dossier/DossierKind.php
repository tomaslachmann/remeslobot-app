<?php

namespace App\Domain\Evals\Kinds\Dossier;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Evals\Cases\CaseFile;
use App\Domain\Evals\Cases\CaseKind;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixtures;
use App\Domain\Evals\Kinds\Turn\Trajectory\ExpectedCall;
use App\Domain\Evals\Kinds\Turn\Trajectory\Trajectory;
use App\Domain\Evals\Kinds\Turn\TurnCase;
use App\Domain\Evals\Kinds\Turn\TurnPlay;
use InvalidArgumentException;

/**
 * Druh `dossier`: složka → rozhodnutí (#228, ADR 0044, CONTEXT: Složka, Rozhodnutí). Případ seeduje složku
 * subjektu (`fixtures`, stejné seedy jako `turn`, plus `cue` s podnětem) a říká, jak se má myslící tah rozhodnout:
 * `decision.one_of` je seznam přijatelných rozhodnutí jako volání nástroje (nástroj a jeho hlavní parametr, ne text,
 * jako `trajectory.calls`) a `decision.forbidden` nástroje, které nesmí zaznít. Rozhodnutí se měří strukturou volání,
 * ne slovy modelu; kvalitu textu případně hodnotí soudce, ale tenhle druh ho nepotřebuje.
 *
 * Je to `turn` v režimu `watcher` s trajektorií z `decision`: běh, opakování (`--repeat`, pass^k) i cena jsou
 * jedno s ostatními případy, nic se podle druhu nevětví.
 *
 * ```yaml
 * kind: dossier
 * company: Hájek podlahy
 * fixtures: {member: {name: Petr Hájek}, messages: […], cue: true}
 * decision:
 *   one_of: [{tool: stay_silent}, {tool: revisit_at}]
 *   forbidden: [ask_for_decision, notify_tradesman]
 * ```
 */
final readonly class DossierKind implements CaseKind
{
    public function __construct(private Fixtures $fixtures, private TurnPlay $play) {}

    public function name(): string
    {
        return 'dossier';
    }

    public function parse(CaseFile $file): EvalCase
    {
        $file->assertKeys(['company', 'fixtures', 'decision']);
        $data = $file->data;

        if (! array_key_exists('fixtures', $data) || ! array_key_exists('decision', $data)) {
            throw new InvalidArgumentException('Případ `dossier` potřebuje `fixtures` a `decision`.');
        }
        $prepared = $this->fixtures->prepare($data['fixtures']);
        // `prepare` už ověřil, že `fixtures` jsou mapa druhů seedu.
        $fixtures = Shape::map($data['fixtures'], 'fixtures');
        if (! array_key_exists('cue', $fixtures)) {
            throw new InvalidArgumentException('Případ `dossier` potřebuje podnět: `fixtures.cue: true`, jinak se Bára nad složkou nezamyslí.');
        }
        $decision = Shape::map($data['decision'], 'decision', ['one_of', 'forbidden']);
        $trajectory = new Trajectory(
            forbidden: Shape::strings($decision['forbidden'] ?? null, 'decision.forbidden'),
            oneOf: array_map(ExpectedCall::fromValue(...), Shape::list($decision['one_of'] ?? null, 'decision.one_of', allowEmpty: false)),
        );
        $trajectory->assertSeeded($fixtures);

        return new TurnCase(
            id: $file->id(),
            mode: AssistantMode::Watcher,
            company: Shape::string($data['company'] ?? null, 'company'),
            fixtures: $prepared,
            customer: null,
            trajectory: $trajectory,
            outcome: [],
            play: $this->play,
            kind: $this->name(),
        );
    }
}
