<?php

namespace App\Domain\Evals\Kinds\Turn\Outcome\ChangeSentence;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Evals\Running\JudgmentExport\JudgmentExport;

/**
 * Předá větu o změnách soudci (ADR 0045): položka exportu, kterou posoudí promptfoo, verdikt doplní
 * `evals:conclude`. Stejnou větu nad stejnými daty a tvrzeními soudce v jednom běhu posoudí jednou,
 * napříč opakováními zvlášť, ať se chyba jednoho verdiktu nezapočítá za všechna.
 */
final readonly class SentenceJudge
{
    public function __construct(private JudgmentExport $export) {}

    /**
     * @param  list<string>  $claims
     * @param  array<string, mixed>  $data  data, ze kterých věta vznikla
     */
    public function submit(TurnWorld $world, array $claims, string $sentence, array $data, ?string $shown): void
    {
        $key = hash('sha256', json_encode(['claims' => $claims, 'sentence_data' => $data, 'sentence' => $sentence], StrictSchema::JSON_FLAGS));

        $this->export->submit('change_sentence', $world->companyId, $claims, [$sentence], $data, $shown === null ? [] : [$shown], $key);
    }
}
