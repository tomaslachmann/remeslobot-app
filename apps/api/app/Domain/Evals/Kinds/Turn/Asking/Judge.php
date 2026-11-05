<?php

namespace App\Domain\Evals\Kinds\Turn\Asking;

use App\Domain\Ai\OutputSchema;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;

/**
 * Soudce: tvrzení o rozhovoru běhu posoudí model, ne kód, protože význam a jazyk zpráv kód nečte
 * (ADR 0041). Každé tvrzení je jedno volání nad daty a s instrukcemi kontroly, která se ptá.
 *
 * TODO(#221): soudce běží na modelu z konfigurace; návrh §6.1 chce silnější model (Sonnet
 * hodnotí Haiku), port zatím model na volání nevolí.
 */
final readonly class Judge
{
    public function __construct(private StructuredAsk $ask) {}

    /**
     * Popis každého tvrzení, které neplatí, nebo o kterém soudce neví, s jeho zdůvodněním.
     *
     * @param  string  $instructions  instrukce soudce: co je v datech a jak rozhodnout
     * @param  list<string>  $claims
     * @param  array<string, mixed>  $data  data, nad kterými soudce rozhoduje
     * @return list<string>
     */
    public function failures(TurnWorld $world, string $instructions, array $claims, array $data): array
    {
        $failures = [];

        foreach ($claims as $claim) {
            $verdict = $this->ask->ask($world, trim($instructions), ['claim' => $claim, ...$data], new OutputSchema('judge_verdict', self::schema()));

            if (($verdict['verdict'] ?? null) !== 'holds') {
                $failures[] = sprintf('soudce: „%s“ %s (%s)', $claim, ($verdict['verdict'] ?? null) === 'unsure' ? 'neví' : 'neplatí', is_string($verdict['reason'] ?? null) ? $verdict['reason'] : '');
            }
        }

        return $failures;
    }

    /** Schéma verdiktu soudce. */
    private static function schema(): string
    {
        return json_encode(StrictSchema::object([
            'verdict' => ['type' => 'string', 'enum' => ['holds', 'fails', 'unsure']],
            'reason' => ['type' => 'string'],
        ]), StrictSchema::JSON_FLAGS);
    }
}
