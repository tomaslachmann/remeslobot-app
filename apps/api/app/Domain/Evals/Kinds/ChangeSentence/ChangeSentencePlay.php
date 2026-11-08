<?php

namespace App\Domain\Evals\Kinds\ChangeSentence;

use App\Domain\Ai\Prompt;
use App\Domain\Assistant\Modes\Tradesman\Changes\ChangeSentenceWriter;
use App\Domain\Company\Persona\AssistantPersonas;
use App\Domain\Company\Persona\CompanyAssistantPersonas;
use App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence\ChangeSentenceCheck;
use App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence\JudgedSentences;
use App\Domain\Evals\Kinds\Turn\World\TurnWorlds;
use App\Domain\Evals\Running\CallLedger;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;
use App\Domain\Evals\Running\RunResult;
use Illuminate\Contracts\Container\Container;

/**
 * Jeden běh případu `change_sentence`: pro každou variantu modelu nový svět se situací z případu,
 * věta touž přípravou jako v aplikaci ({@see ChangeSentenceCheck}), kontroly kódem
 * ({@see SentenceFacts}) a soudce. Do reportu jde za variantu věta, verdikty, cena a latence.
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
        // Oslovení zatím nejde nastavit ve firmě (TODO(#303)), případ ho určí za ni.
        $this->container->instance(AssistantPersonas::class, new FixedAddressPersonas($this->container->make(CompanyAssistantPersonas::class), $case->address));

        $judged = new JudgedSentences;

        try {
            $results = [];
            foreach ($variants as $variant) {
                $results[$variant->name] = $variant->during(fn () => $this->play($case, $variant, $calls, $judged));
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
    private function play(ChangeSentenceCase $case, SentenceVariant $variant, CallLedger $calls, JudgedSentences $judged): array
    {
        $before = count($calls->records());
        $world = $this->worlds->create($case->company);
        foreach ($case->fixtures as $seed) {
            $seed($world);
        }
        $verdict = $this->export->forVariant($variant->name, fn () => $this->check->verify($world, array_values($case->claims), $judged));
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
            'naturalness' => $verdict->naturalness,
            'claim_ids' => $ids,
            'claims' => array_map(fn (array $claim, int $index) => ['id' => $ids[$index], 'verdict' => $claim['verdict'], 'reason' => $claim['reason']], $verdict->claims, array_keys($verdict->claims)),
            'failures' => [...$verdict->failures(), ...($facts?->failures() ?? [])],
            'sentence_call' => self::measured($sentenceCall),
            'judge_call' => self::measured(self::call($records, Prompt::PURPOSE_EVAL)),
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
        return $record === null ? null : array_intersect_key($record, array_flip(['model', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_5m_tokens', 'cache_write_1h_tokens', 'cost_microusd', 'latency_ms']));
    }
}
