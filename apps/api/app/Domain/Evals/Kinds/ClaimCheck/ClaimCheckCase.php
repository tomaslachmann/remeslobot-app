<?php

namespace App\Domain\Evals\Kinds\ClaimCheck;

use App\Domain\Ai\ModelFailed;
use App\Domain\Ai\OffSchemaReply;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\JudgmentExport\ClaimCheck\ClaimCheckJudgment;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;
use App\Domain\Evals\Running\RunResult;
use Closure;

/**
 * Případ druhu `claim_check` ({@see ClaimCheckKind}): verdikt kontroly stejnou cestou jako v aplikaci, i s ověřením
 * nálezu druhým voláním ({@see ClaimCheck::verdict()}). Jestli kontrola text zastavila, spočítá kód; jestli ho zastavila
 * kvůli správné věci, posoudí u zastavené chybné odpovědi soudce ({@see ClaimCheckJudgment}). Každé číslo je zvláštní metrika.
 */
final readonly class ClaimCheckCase implements EvalCase
{
    /**
     * @param  string  $checkKind  jméno druhu kontroly
     * @param  array<string, mixed>  $subject
     * @param  string|null  $mistake  co je v odpovědi špatně; `null` = správná odpověď, kontrola nesmí najít nic
     * @param  bool  $complex  odpověď má víc chyb najednou; metriky se počítají zvlášť
     * @param  Closure(): ClaimCheck  $check
     */
    public function __construct(
        private string $id,
        private string $checkKind,
        private array $subject,
        private ?string $mistake,
        private bool $complex,
        private TurnWorlds $worlds,
        private Closure $check,
        private JudgmentExport $judgments,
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
        } catch (ModelFailed|OffSchemaReply $failure) {
            return $this->result($calls, null, ["volání selhalo: {$failure->getMessage()}"]);
        }
        $stopped = $findings !== [];
        if ($this->mistake === null) {
            return $this->result($calls, $findings, array_map(fn (string $finding): string => "nález u správné odpovědi: {$finding}", $findings), ['correct_passed' => ! $stopped]);
        }
        if (! $stopped) {
            return $this->result($calls, [], ['kontrola nic nenašla'], ['stopped' => false, ...array_fill_keys(array_keys(ClaimCheckJudgment::CLAIMS), false)]);
        }
        $submit = fn () => $this->judgments->submit(
            ClaimCheckJudgment::NAME, $company, array_values(ClaimCheckJudgment::CLAIMS), $findings,
            ['mistake' => $this->mistake, 'findings' => $findings, ...$this->subject], evidenceNeeded: false,
        );
        $this->complex ? $this->judgments->forVariant(ClaimCheckJudgment::COMPLEX, $submit) : $submit();

        return $this->result($calls, $findings, [], ['stopped' => true]);
    }

    /**
     * @param  list<string>|null  $findings  `null` = kontrola neodpověděla
     * @param  list<string>  $failures
     * @param  array<string, bool>  $metrics
     */
    private function result(CallLedger $calls, ?array $findings, array $failures, array $metrics = []): RunResult
    {
        $named = [];
        foreach ($metrics as $name => $held) {
            $named[ClaimCheckJudgment::metric($name, $this->complex ? ClaimCheckJudgment::COMPLEX : null)] = [$held];
        }

        return new RunResult($failures, ['check_findings' => $findings, 'text' => $calls->last()?->received()?->text() ?? ''], $named);
    }
}
