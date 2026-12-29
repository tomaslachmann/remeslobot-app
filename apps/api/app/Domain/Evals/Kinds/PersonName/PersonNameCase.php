<?php

namespace App\Domain\Evals\Kinds\PersonName;

use App\Domain\Ai\ModelFailed;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\RunResult;
use App\Domain\People\Names\NameForms;
use App\Domain\People\Names\PersonNameAsk;
use App\Domain\People\PersonKind;
use App\Domain\Users\Gender\AccountGenderAsk;
use App\Support\Tenancy\CompanyContext;

/**
 * Případ druhu `person_name` ({@see PersonNameKind}): jedno volání a shoda každého pole.
 */
final readonly class PersonNameCase implements EvalCase
{
    /**
     * @param  array<string, list<string>>  $expect  správné možnosti každého pole
     */
    public function __construct(
        private string $id,
        private string $name,
        private PersonKind $personKind,
        private array $expect,
        private TurnWorlds $worlds,
        private PersonNameAsk $ask,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function kind(): string
    {
        return 'person_name';
    }

    public function variants(): array
    {
        return [];
    }

    public function assertSupported(): void
    {
        UnsupportedModeSettings::assertEval('person_name', $this->ask->assertSupported(...));
    }

    public function run(CallLedger $calls): RunResult
    {
        $company = $this->worlds->create('Eval jména')->companyId;

        try {
            $forms = CompanyContext::actingFor($company, fn () => $this->ask->ask($this->name, $this->personKind))?->toArray();
            // Nejistý rod tvary nenesou, případ ho čeká jménem.
            $forms = $forms === null ? null : [...$forms, NameForms::GENDER => $forms[NameForms::GENDER] ?? AccountGenderAsk::UNKNOWN];
            $failures = $forms === null ? ['model vrátil tvary mimo tvar'] : $this->failures($forms);
        } catch (ModelFailed $failure) {
            $forms = null;
            $failures = ["volání selhalo: {$failure->getMessage()}"];
        }

        return new RunResult($failures, ['name' => $this->name, 'forms' => $forms, 'text' => $calls->last()?->received()?->text() ?? '']);
    }

    /**
     * @param  array<string, string>  $forms
     * @return list<string>
     */
    private function failures(array $forms): array
    {
        $failures = [];
        foreach ($this->expect as $field => $accepted) {
            if (! in_array($forms[$field] ?? null, $accepted, true)) {
                $failures[] = sprintf('%s: „%s“, čekáno %s', $field, $forms[$field] ?? '', implode(' nebo ', $accepted));
            }
        }

        return $failures;
    }
}
