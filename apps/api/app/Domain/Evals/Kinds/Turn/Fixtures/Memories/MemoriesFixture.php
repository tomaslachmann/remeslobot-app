<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Memories;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\Memories\MemoryKind;
use App\Domain\Memories\MemoryOrigin;
use App\Domain\Memories\MemorySubject;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\PersonLookup;
use App\Support\Tenancy\CompanyContext;
use Closure;
use LogicException;
use RuntimeException;

/**
 * `fixtures.memories`: co si Bára už pamatuje, když rozhovor začne, aby měla co dohledat (#851).
 * Paměť s `phone` je o člověku z `fixtures.people`, bez něj je bez vazby. Zapisuje ji
 * `RememberMemory` za řemeslníka z `fixtures.member`, jako by jí to řekl (fakt, původ `said`).
 * ID pamětí zapíše do seedu světa v pořadí z případu.
 *
 * ```yaml
 * memories:
 *   - {phone: '+420777123456', text: Zvonit dvakrát, mají psa.}
 * ```
 */
final readonly class MemoriesFixture implements Fixture
{
    public function __construct(
        private Actions $actions,
        private PersonLookup $people,
    ) {}

    public function name(): string
    {
        return 'memories';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $memories = array_map(function (mixed $value): array {
            $memory = Shape::map($value, 'fixtures.memories', ['phone', 'text']);

            return [
                'phone' => Shape::optionalString($memory['phone'] ?? null, 'fixtures.memories.phone'),
                'text' => Shape::string($memory['text'] ?? null, 'fixtures.memories.text'),
            ];
        }, Shape::list($config, 'fixtures.memories', allowEmpty: false));

        return function (TurnWorld $world) use ($memories): void {
            $member = $world->seeds->id('member', 0) ?? throw new RuntimeException('`fixtures.memories` potřebují řemeslníka z `fixtures.member`.');

            foreach ($memories as $memory) {
                $personId = $memory['phone'] === '' ? null : $this->person($world, $memory['phone']);
                $subject = $personId === null ? MemorySubject::None : MemorySubject::Person;
                $result = $this->actions->run(
                    Actor::tradesman($world->companyId, $member),
                    new RememberMemory($subject->value, $personId, MemoryKind::Fact->value, $memory['text'], MemoryOrigin::Said->value),
                );

                if (! $result->ok()) {
                    throw new RuntimeException("Paměť z `fixtures.memories` nešlo zapsat: {$result->reason}");
                }
                $memoryId = $result->data['memory_id'] ?? null;
                $world->seeds->add($this->name(), is_string($memoryId) ? $memoryId : throw new LogicException('RememberMemory nevrátil `memory_id`.'));
            }
        };
    }

    private function person(TurnWorld $world, string $phone): string
    {
        try {
            $personId = CompanyContext::run($world->companyId, fn () => $this->people->byIdentifier('phone', $phone)?->id);
        } catch (InvalidIdentifier $invalid) {
            throw new RuntimeException("Telefon paměti z `fixtures.memories` není platný: {$invalid->getMessage()}", previous: $invalid);
        }

        return $personId ?? throw new RuntimeException("Paměť z `fixtures.memories` je o člověku s telefonem {$phone}, kterého `fixtures.people` neznají.");
    }
}
