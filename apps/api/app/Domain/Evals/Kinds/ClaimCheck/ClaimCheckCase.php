<?php

namespace App\Domain\Evals\Kinds\ClaimCheck;

use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OffSchemaReply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\RunResult;
use Closure;

/**
 * Případ druhu `claim_check` ({@see ClaimCheckKind}): verdikt kontroly stejnou cestou jako v aplikaci, i s ověřením
 * nálezu druhým voláním ({@see ClaimCheck::verdict()}).
 */
final readonly class ClaimCheckCase implements EvalCase
{
    /**
     * @param  string  $checkKind  jméno druhu kontroly
     * @param  array<string, mixed>  $subject
     * @param  list<string>|null  $finds  co musí v nálezech zaznít; prázdné = kontrola nesmí najít nic, `null` = stačí jakýkoli nález
     * @param  Closure(): ClaimCheck  $check
     */
    public function __construct(
        private string $id,
        private string $checkKind,
        private array $subject,
        private ?array $finds,
        private TurnWorlds $worlds,
        private Closure $check,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function kind(): string
    {
        return 'claim_check';
    }

    public function variants(): array
    {
        return [];
    }

    public function assertSupported(): void
    {
        UnsupportedModeSettings::assertEval('claim_check', fn () => ($this->check)()->assertSupported());
    }

    public function run(CallLedger $calls): RunResult
    {
        $company = $this->worlds->create('Eval kontroly')->companyId;

        try {
            $findings = ($this->check)()->verdict($company, $this->checkKind, $this->subject)->findings;
            $failures = $this->failures($findings);
        } catch (ModelFailed|OffSchemaReply $failure) {
            $findings = null;
            $failures = ["volání selhalo: {$failure->getMessage()}"];
        }

        return new RunResult($failures, ['check_findings' => $findings, 'text' => $calls->last()?->received()?->text() ?? '']);
    }

    /**
     * @param  list<string>  $findings
     * @return list<string>
     */
    private function failures(array $findings): array
    {
        if ($this->finds === null) {
            return $findings === [] ? ['kontrola nic nenašla'] : [];
        }
        if ($this->finds === []) {
            return array_map(fn (string $finding): string => "nález u správné odpovědi: {$finding}", $findings);
        }
        $said = implode("\n", $findings);

        return array_values(array_map(
            fn (string $expected): string => "v nálezech chybí „{$expected}“",
            array_filter($this->finds, fn (string $expected): bool => ! str_contains($said, $expected)),
        ));
    }
}
