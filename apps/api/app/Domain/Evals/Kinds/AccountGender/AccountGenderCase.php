<?php

namespace App\Domain\Evals\Kinds\AccountGender;

use App\Domain\Ai\ModelFailed;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\RunResult;
use App\Domain\Users\Gender\AccountGenderAsk;
use App\Support\Tenancy\CompanyContext;

/**
 * Případ druhu `account_gender` ({@see AccountGenderKind}): jedno volání a shoda rodu.
 */
final readonly class AccountGenderCase implements EvalCase
{
    /**
     * @param  list<string>  $expect  správné možnosti rodu
     */
    public function __construct(
        private string $id,
        private string $name,
        private array $expect,
        private TurnWorlds $worlds,
        private AccountGenderAsk $ask,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function kind(): string
    {
        return 'account_gender';
    }

    public function variants(): array
    {
        return [];
    }

    public function assertSupported(): void
    {
        UnsupportedModeSettings::assertEval('account_gender', $this->ask->assertSupported(...));
    }

    public function run(CallLedger $calls): RunResult
    {
        $company = $this->worlds->create('Eval rodu')->companyId;

        try {
            $gender = CompanyContext::actingFor($company, fn () => $this->ask->ask($this->name))->value ?? AccountGenderAsk::UNKNOWN;
            $failures = in_array($gender, $this->expect, true) ? [] : [sprintf('gender: „%s“, čekáno %s', $gender, implode(' nebo ', $this->expect))];
        } catch (ModelFailed $failure) {
            $gender = null;
            $failures = ["volání selhalo: {$failure->getMessage()}"];
        }

        return new RunResult($failures, ['name' => $this->name, 'gender' => $gender, 'text' => $calls->last()?->received()?->text() ?? '']);
    }
}
