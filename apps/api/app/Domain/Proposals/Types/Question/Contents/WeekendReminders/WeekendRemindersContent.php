<?php

namespace App\Domain\Proposals\Types\Question\Contents\WeekendReminders;

use App\Domain\Proposals\Commands\WeekendReminders\WeekendRemindersCommand;
use App\Domain\Proposals\Types\CommandCall;
use App\Domain\Proposals\Types\PayloadSchema;
use App\Domain\Proposals\Types\Question\QuestionContentModule;

/**
 * „Víkend máš v okně zpráv zakázaný. Platí to i pro připomínky termínů?“ (#36, zakladatel
 * 3. 11. 2026 k review #186: „jestli vyslovne zakazal, tak se ho zeptame jestli to plati i na
 * tyhle veci atd. privilegia davame vpodstate na vse“). `{"kind": "weekend_reminders"}`; větu
 * složí aplikace. `allow` připomínky o víkendu dovolí, `keep` zákaz potvrdí; obojí se pamatuje.
 */
final readonly class WeekendRemindersContent extends QuestionContentModule
{
    public const string NAME = 'weekend_reminders';

    /** Možnost => zda připomínky o víkendu smí. */
    private const array ALLOWED = ['allow' => true, 'keep' => false];

    public function name(): string
    {
        return self::NAME;
    }

    public function payloadSchema(): string
    {
        return PayloadSchema::json($this->shape());
    }

    /**
     * Tvar obsahu: schéma pro kontrakt i seznam polí pro validaci.
     *
     * @return array{type: 'object', properties: array<string, mixed>, required: list<string>, additionalProperties: false}
     */
    private function shape(): array
    {
        return PayloadSchema::object(['kind' => PayloadSchema::names($this->name())]);
    }

    public function validate(array $payload, string $code): void
    {
        PayloadSchema::only($payload, $this->shape(), $code);
    }

    public function options(array $payload): array
    {
        return array_keys(self::ALLOWED);
    }

    public function command(array $payload, array $answer): ?CommandCall
    {
        $option = $answer['option'] ?? null;
        $allowed = is_string($option) ? self::ALLOWED[$option] ?? null : null;

        return $allowed === null ? null : new CommandCall(WeekendRemindersCommand::NAME, ['allowed' => $allowed]);
    }
}
