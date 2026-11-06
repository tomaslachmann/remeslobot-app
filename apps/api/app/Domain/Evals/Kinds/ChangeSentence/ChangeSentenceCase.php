<?php

namespace App\Domain\Evals\Kinds\ChangeSentence;

use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Evals\Cases\EvalCase;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\RunResult;
use Closure;

/**
 * Případ druhu `change_sentence` ({@see ChangeSentenceKind}): situace v rozhovoru a tvrzení o větě.
 * Běh pouští {@see ChangeSentencePlay}.
 */
final readonly class ChangeSentenceCase implements EvalCase
{
    /**
     * @param  list<Closure(TurnWorld): void>  $fixtures  seedy v pořadí
     * @param  array<string, string>  $claims  id tvrzení => tvrzení
     * @param  list<string>  $names  kmeny jmen z dat, která kód ve větě hledá
     */
    public function __construct(
        private string $id,
        public string $company,
        public array $fixtures,
        public array $claims,
        public array $names,
        public TradesmanAddress $address,
        public bool $compare,
        private ChangeSentencePlay $play,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    public function kind(): string
    {
        return ChangeSentenceKind::NAME;
    }

    public function variants(): array
    {
        return $this->compare ? array_map(fn (SentenceVariant $variant) => $variant->name, $this->sentenceVariants()) : [];
    }

    /** @return list<SentenceVariant> */
    public function sentenceVariants(): array
    {
        return $this->compare ? SentenceVariant::compared() : [SentenceVariant::configured()];
    }

    public function assertSupported(): void
    {
        $this->play->assertSupported($this);
    }

    public function run(CallLedger $calls): RunResult
    {
        return $this->play->run($this, $calls);
    }
}
