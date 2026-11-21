<?php

namespace App\Domain\Assistant\RepeatedCalls;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Internal\TurnSteps;

/**
 * Opakované volání téhož nástroje se stejným vstupem (#1275, rozhodnutí zakladatele 21. 11. 2026: ochrana proti
 * zacyklení stojí na penězích tahu, detekci opakování a jedné pojistce kol, ne na nízkém počtu volání).
 *
 * Třetí stejné volání brána odmítne, když dvě předchozí provedená volání téhož nástroje se stejným vstupem
 * (otisk, {@see Fingerprint}) skončila stejným výsledkem: další opakování nic nového nepřinese. Jiný vstup
 * nebo jiný výsledek projde. Provedený příkaz jiného nástroje mezi nimi počítadlo vynuluje: čtení po zápisu
 * může vrátit nový stav, takže se nepočítá jako opakování.
 */
final readonly class RepeatedCallGuard
{
    /** Kolikrát po sobě smí stejné volání skončit stejným výsledkem, než se další odmítne. */
    public const int SAME_RESULTS = 2;

    public const string REFUSAL = 'Tohle volání jsi v tomto tahu už dvakrát provedl se stejným vstupem a stejným výsledkem, opakování nic nového nepřinese. Použij, co už víš, nebo zkus jiný vstup či jiný nástroj.';

    /** Proč brána volání nepustí, nebo `null`. */
    public function refusal(TurnSteps $steps, ToolCall $call): ?string
    {
        $input = Fingerprint::input($call);
        $results = [];

        foreach ($steps->toolResults() as $step) {
            if ($step->tool_name === $call->name && $step->input_hash === $input && $step->result_hash !== null) {
                $results[] = $step->result_hash;
            } elseif ($step->action_invocation_id !== null) {
                $results = [];
            }
        }

        $last = array_slice($results, -self::SAME_RESULTS);

        return count($last) === self::SAME_RESULTS && count(array_unique($last)) === 1 ? self::REFUSAL : null;
    }
}
