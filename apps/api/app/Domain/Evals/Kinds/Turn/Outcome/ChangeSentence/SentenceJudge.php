<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Message;
use App\Domain\Ai\Model;
use App\Domain\Ai\Models;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Thinking;
use App\Domain\Assistant\Modes\UnsupportedModeSettings;
use App\Domain\Evals\Kinds\Turn\Asking\StructuredAsk;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;
use Illuminate\Support\Facades\Config;

/**
 * Soudce věty o změnách: jeden a pevný (`ai.evals.change_sentence_judge`), silnější než testovaný
 * model a nezávislý na něm i na `--model`. Všechna tvrzení o větě posoudí jedním voláním: tvrzení
 * jsou dělená, soudce rozhoduje o každém zvlášť a na srovnání by volání po jednom nestačil rozpočet.
 * Pokyny, tvrzení a data jsou v kešovaném prefixu, věta v poslední zprávě. Stejnou větu nad stejnými
 * daty posoudí v jednom běhu jednou ({@see JudgedSentences}); napříč opakováními zvlášť, ať se chyba
 * jednoho verdiktu nezapočítá za všechna.
 */
final readonly class SentenceJudge
{
    public const string SCHEMA = 'change_sentence_verdicts';

    private const Thinking THINKING = Thinking::Adaptive;

    public function __construct(private Models $models, private StructuredAsk $ask, private JudgmentExport $export) {}

    public function assertSupported(): void
    {
        UnsupportedModeSettings::assertEval(
            'Soudce věty',
            fn () => $this->model()->assertSupports(self::THINKING, $this->effort()),
            'Oprav ai.evals.change_sentence_judge.',
        );
    }

    private function model(): Model
    {
        return $this->models->named(Config::string('ai.evals.change_sentence_judge.model'));
    }

    private function effort(): ?Effort
    {
        return Effort::fromConfig(Config::get('ai.evals.change_sentence_judge.effort'), 'ai.evals.change_sentence_judge.effort');
    }

    /**
     * @param  list<string>  $claims
     * @param  array<string, mixed>  $data  data, ze kterých věta vznikla
     * @return array{claims: list<array{claim: string, verdict: string, reason: string}>, naturalness: ?int}
     */
    public function verdicts(TurnWorld $world, array $claims, string $sentence, array $data, JudgedSentences $run, ?string $shown): array
    {
        $numbered = [];
        foreach ($claims as $index => $claim) {
            $numbered[] = ['claim' => $index, 'text' => $claim];
        }
        $context = json_encode(['claims' => $numbered, 'sentence_data' => $data], StrictSchema::JSON_FLAGS);
        $key = hash('sha256', $context."\n".$sentence);

        return $this->export->capture('change_sentence', $world->companyId, $claims, [$sentence], $data,
            fn () => $run->remember($key, fn () => self::read($claims, $this->ask->answer($world, $this->model(), new Prompt(
                system: '',
                messages: [Message::user('Věta: '.json_encode($sentence, StrictSchema::JSON_FLAGS))],
                purpose: Prompt::PURPOSE_EVAL,
                outputSchema: new OutputSchema(self::SCHEMA, self::schema()),
                effort: $this->effort(),
                thinking: self::THINKING,
                stablePrefix: [
                    PrefixSegment::short(trim((string) file_get_contents(__DIR__.'/judge.md'))),
                    PrefixSegment::short($context),
                ],
            )))),
            shownText: $shown === null ? [] : [$shown],
        );
    }

    /**
     * Tvrzení, ke kterému soudce nic neřekl, je nerozhodnuté, ne splněné.
     *
     * @param  list<string>  $claims
     * @param  array<string, mixed>  $answer
     * @return array{claims: list<array{claim: string, verdict: string, reason: string}>, naturalness: ?int}
     */
    private static function read(array $claims, array $answer): array
    {
        $holds = is_array($answer['holds'] ?? null) ? $answer['holds'] : [];
        $others = [];
        foreach (is_array($answer['others'] ?? null) ? $answer['others'] : [] as $other) {
            if (is_array($other) && is_int($other['claim'] ?? null)) {
                $others[$other['claim']] = $other;
            }
        }
        $read = [];
        foreach ($claims as $index => $claim) {
            $other = $others[$index] ?? null;
            $read[] = match (true) {
                $other !== null => ['claim' => $claim, 'verdict' => is_string($other['verdict'] ?? null) ? $other['verdict'] : 'unsure', 'reason' => is_string($other['reason'] ?? null) ? $other['reason'] : ''],
                in_array($index, $holds, true) => ['claim' => $claim, 'verdict' => 'holds', 'reason' => ''],
                default => ['claim' => $claim, 'verdict' => 'unsure', 'reason' => 'soudce se k tvrzení nevyjádřil'],
            };
        }

        return ['claims' => $read, 'naturalness' => is_int($answer['naturalness'] ?? null) ? $answer['naturalness'] : null];
    }

    private static function schema(): string
    {
        return json_encode(StrictSchema::object([
            'holds' => ['type' => 'array', 'items' => ['type' => 'integer']],
            'others' => ['type' => 'array', 'items' => StrictSchema::object([
                'claim' => ['type' => 'integer'],
                'reason' => ['type' => 'string'],
                'verdict' => ['type' => 'string', 'enum' => ['fails', 'unsure']],
            ])],
            'naturalness' => ['type' => 'integer'],
        ]), StrictSchema::JSON_FLAGS);
    }
}
