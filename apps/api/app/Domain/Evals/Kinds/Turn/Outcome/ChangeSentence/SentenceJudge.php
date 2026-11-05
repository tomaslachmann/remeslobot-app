<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence;

use App\Domain\Ai\Effort;
use App\Domain\Ai\Message;
use App\Domain\Ai\Models;
use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\PrefixSegment;
use App\Domain\Ai\Prompt;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Ai\Thinking;
use App\Domain\Evals\Kinds\Turn\Asking\StructuredAsk;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use Illuminate\Support\Facades\Config;

/**
 * Soudce věty o změnách: jeden a pevný (`ai.evals.change_sentence_judge`), silnější než testovaný
 * model a nezávislý na něm i na `--model`. Všechna tvrzení o větě posoudí jedním voláním: tvrzení
 * jsou dělená, soudce rozhoduje o každém zvlášť a na srovnání by volání po jednom nestačil rozpočet.
 * Pokyny, tvrzení a data jsou v kešovaném prefixu, věta v poslední zprávě.
 */
final readonly class SentenceJudge
{
    public const string SCHEMA = 'change_sentence_verdicts';

    public function __construct(private Models $models, private StructuredAsk $ask) {}

    /**
     * @param  list<string>  $claims
     * @param  array<string, mixed>  $data  data, ze kterých věta vznikla
     * @return list<array{claim: string, verdict: string, reason: string}>
     */
    public function verdicts(TurnWorld $world, array $claims, string $sentence, array $data): array
    {
        $numbered = [];
        foreach ($claims as $index => $claim) {
            $numbered[] = ['claim' => $index, 'text' => $claim];
        }
        $answer = $this->ask->answer($world, $this->models->named(Config::string('ai.evals.change_sentence_judge.model')), new Prompt(
            system: '',
            messages: [Message::user('Věta: '.json_encode($sentence, StrictSchema::JSON_FLAGS))],
            purpose: Prompt::PURPOSE_EVAL,
            outputSchema: new OutputSchema(self::SCHEMA, self::schema()),
            effort: Effort::fromConfig(Config::get('ai.evals.change_sentence_judge.effort')),
            thinking: Thinking::Adaptive,
            stablePrefix: [
                PrefixSegment::short(trim((string) file_get_contents(__DIR__.'/judge.md'))),
                PrefixSegment::short(json_encode(['claims' => $numbered, 'sentence_data' => $data], StrictSchema::JSON_FLAGS)),
            ],
        ));

        return self::read($claims, $answer);
    }

    /**
     * Tvrzení, ke kterému soudce nic neřekl, je nerozhodnuté, ne splněné.
     *
     * @param  list<string>  $claims
     * @param  array<string, mixed>  $answer
     * @return list<array{claim: string, verdict: string, reason: string}>
     */
    private static function read(array $claims, array $answer): array
    {
        $given = [];
        foreach (is_array($answer['verdicts'] ?? null) ? $answer['verdicts'] : [] as $verdict) {
            if (is_array($verdict) && is_int($verdict['claim'] ?? null)) {
                $given[$verdict['claim']] = $verdict;
            }
        }
        $read = [];
        foreach ($claims as $index => $claim) {
            $verdict = $given[$index] ?? [];
            $read[] = [
                'claim' => $claim,
                'verdict' => is_string($verdict['verdict'] ?? null) ? $verdict['verdict'] : 'unsure',
                'reason' => is_string($verdict['reason'] ?? null) ? $verdict['reason'] : 'soudce se k tvrzení nevyjádřil',
            ];
        }

        return $read;
    }

    private static function schema(): string
    {
        return json_encode(StrictSchema::object([
            'verdicts' => ['type' => 'array', 'items' => StrictSchema::object([
                'claim' => ['type' => 'integer'],
                'verdict' => ['type' => 'string', 'enum' => ['holds', 'fails', 'unsure']],
                'reason' => ['type' => 'string'],
            ])],
        ]), StrictSchema::JSON_FLAGS);
    }
}
