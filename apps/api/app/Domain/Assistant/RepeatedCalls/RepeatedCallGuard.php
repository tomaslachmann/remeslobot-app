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
 * může vrátit nový stav, takže se nepočítá jako opakování. Opakovaný příkaz téhož nástroje se stejným vstupem nenuluje:
 * shoda má přednost, třetí stejný příkaz se stejným výsledkem je opakování. Strop volání režimu se vyhodnotí dřív.
 * Tři stejná volání v jedné odpovědi (paralelní režimy) se vidí až od další odpovědi: kroky se čtou na začátku odpovědi,
 * po obnově tahu je ale vidět hned. Odmítnuté opakování bere místo ve stropu volání jako každé odmítnuté volání.
 */
final readonly class RepeatedCallGuard
{
    /** Kolikrát po sobě smí stejné volání skončit stejným výsledkem, než se další odmítne. */
    public const int SAME_RESULTS = 2;

    /** TODO(#746): věta je nová, měření evalem (zatím se evaly nespouštějí). */
    public const string REFUSAL = 'Tohle volání už v tomto tahu dvakrát proběhlo se stejným vstupem a stejným výsledkem, opakování nic nového nepřinese. Použij, co už víš, nebo zkus jiný vstup či jiný nástroj.';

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
