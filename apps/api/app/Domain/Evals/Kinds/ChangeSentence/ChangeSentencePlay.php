<?php

namespace App\Domain\Evals\Kinds\ChangeSentence;

use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceWriter;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\CompanyAssistantPersonas;
use App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence\ChangeSentenceCheck;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;
use App\Domain\Evals\Running\RunResult;
use Illuminate\Contracts\Container\Container;

/**
 * Jeden běh případu `change_sentence`: pro každou variantu modelu nový svět se situací z případu,
 * věta touž přípravou jako v aplikaci ({@see ChangeSentenceCheck}), kontroly kódem
 * ({@see SentenceFacts}) a položka pro soudce. Do reportu jde za variantu věta, cena a latence;
 * `claims`, `naturalness` a `judge_call` doplní `evals:conclude`.
 */
final readonly class ChangeSentencePlay
{
    public function __construct(
        private Container $container,
        private TurnWorlds $worlds,
        private ChangeSentenceCheck $check,
        private JudgmentExport $export,
    ) {}

    public function assertSupported(ChangeSentenceCase $case): void
    {
        foreach ($case->sentenceVariants() as $variant) {
            $variant->during(fn () => $this->check->assertSupported($case->compare ? $variant->name : null));
        }
    }

    public function run(ChangeSentenceCase $case, CallLedger $calls): RunResult
    {
        $variants = $case->sentenceVariants();
        // Oslovení je u člena (#1646); případ ho určí napevno, ať se věta vyhodnotí v tykání i vykání.
        $this->container->instance(AssistantPersonas::class, new FixedAddressPersonas($this->container->make(CompanyAssistantPersonas::class), $case->address));

        try {
            $results = [];
            foreach ($variants as $variant) {
                $results[$variant->name] = $variant->during(fn () => $this->play($case, $variant, $calls));
            }
        } finally {
            $this->container->forgetInstance(AssistantPersonas::class);
        }
        $failures = [];
        foreach ($results as $name => $result) {
            /** @var list<string> $failed */
            $failed = $result['failures'];
            array_push($failures, ...array_map(fn (string $failure) => "{$name}: {$failure}", $failed));
        }

        return new RunResult($failures, ['variants' => $results]);
    }

    /**
     * @return array<string, mixed>
     */
    private function play(ChangeSentenceCase $case, SentenceVariant $variant, CallLedger $calls): array
    {
        $before = count($calls->records());
        $world = $this->worlds->create($case->company);
        foreach ($case->fixtures as $seed) {
            $seed($world);
        }
        $verdict = $this->export->forVariant($variant->name, fn () => $this->check->verify($world, array_values($case->claims)));
        $ids = array_keys($case->claims);
        $facts = $verdict->sentence === null ? null : SentenceFacts::of($verdict->sentence, $case->names);
        $records = array_slice($calls->records(), $before);
        $sentenceCall = self::call($records, ChangeSentenceWriter::PURPOSE);

        return [
            'model' => $sentenceCall['model'] ?? null,
            'thinking' => $variant->thinking,
            'effort' => $variant->effort,
            'sentence' => $verdict->sentence,
            'facts' => $facts,
            'waiting_total' => $verdict->data['waiting_total'] ?? 0,
            'naturalness' => null,
            'claim_ids' => $ids,
            'claims' => [],
            'failures' => [...$verdict->problems, ...($facts?->failures() ?? [])],
            'sentence_call' => self::measured($sentenceCall),
            'judge_call' => null,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $records
     * @return array<string, mixed>|null
     */
    private static function call(array $records, string $purpose): ?array
    {
        foreach ($records as $record) {
            if (($record['purpose'] ?? null) === $purpose) {
                return $record;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $record
     * @return array<string, mixed>|null
     */
    private static function measured(?array $record): ?array
    {
        return $record === null ? null : array_intersect_key($record, array_flip(['model', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_short_tokens', 'cache_write_long_tokens', 'cost_microusd', 'latency_ms']));
    }
}
