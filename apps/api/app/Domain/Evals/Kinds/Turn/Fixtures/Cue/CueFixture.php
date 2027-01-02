<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Cue;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Company\Company;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * `fixtures.cue`: podnět, který probudí myslící tah nad subjektem případu (CONTEXT: Podnět), tedy důvod, proč se
 * Bára nad složkou zamyslí. Zakládá ho stejná akce jako v aplikaci ({@see RecordCue}). Události seedu se před
 * měřeným tahem samy nezpracují, takže podnět, který by jinak založil konzument, musí být tady. Výjimkou jsou
 * případy se seedy `decided` a `returned`: ty konzumenty pouští už v seedu, z jejich událostí vzniknou i skutečné
 * podněty a tah vezme je i tenhle. Seed jde jako poslední, ať je složka hotová, než na ni přijde řada.
 *
 * ```yaml
 * cue: true # událost
 * cue: {kind: revisit} # nebo `clock`: čas porady
 * ```
 */
final readonly class CueFixture implements Fixture
{
    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return 'cue';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $kind = self::kind($config);

        return function (TurnWorld $world) use ($kind): void {
            $subject = $world->subject();
            $today = $world->read(fn () => Company::current()->today());
            $result = $this->actions->run(Actor::system($world->companyId), new RecordCue(
                $subject->type(), $subject->id(), $kind, 'eval:'.Str::uuid7(), now()->toIso8601ZuluString('microsecond'), (string) $today,
            ));

            if (! $result->ok()) {
                throw new RuntimeException("Podnět z `fixtures.cue` nešel založit: {$result->reason}");
            }
        };
    }

    /** Proč se má Bára zamyslet; samotné `true` je událost. */
    private static function kind(mixed $config): CueKind
    {
        if ($config === true) {
            return CueKind::Event;
        }
        if ($config === false || $config === null) {
            throw new InvalidArgumentException('`fixtures.cue` je `true`: bez podnětu ho vynech.');
        }
        $kind = Shape::string(Shape::map($config, 'fixtures.cue', ['kind'])['kind'] ?? null, 'fixtures.cue.kind');

        return CueKind::tryFrom($kind) ?? throw Shape::invalid('fixtures.cue.kind', $kind, 'druh podnětu');
    }
}
