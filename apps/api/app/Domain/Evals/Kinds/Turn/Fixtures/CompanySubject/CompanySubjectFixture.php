<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\CompanySubject;

use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\Subjects\Company\CompanyWorldSubject;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Closure;
use InvalidArgumentException;

/**
 * `fixtures.company_subject`: případ `dossier` běží nad celou firmou, jako porada. Podnět porady dá `fixtures.cue: {kind: clock}`;
 * píše se řemeslníkovi z `fixtures.member`.
 *
 * ```yaml
 * company_subject: true
 * ```
 */
final readonly class CompanySubjectFixture implements Fixture
{
    public function name(): string
    {
        return 'company_subject';
    }

    public function opensConversation(): bool
    {
        return true;
    }

    public function prepare(mixed $config): Closure
    {
        if (! Shape::bool($config, 'fixtures.company_subject', false)) {
            throw new InvalidArgumentException('`fixtures.company_subject` je `true`: bez porady ho vynech.');
        }

        return fn (TurnWorld $world) => $world->open(new CompanyWorldSubject($world->companyId));
    }
}
