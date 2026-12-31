<?php

namespace App\Domain\Evals\Running\JudgmentExport\ClaimCheck;

use App\Domain\Evals\Running\Conclusion\JudgeVerdict;
use App\Domain\Evals\Running\JudgmentExport\JudgmentKind;

/** Nálezy kontroly u zastavené chybné odpovědi (#137): poznaly podstatu chyby? Co to znamená, říká `Kinds/ClaimCheck/judge.md`. */
final readonly class ClaimCheckJudgment implements JudgmentKind
{
    public const string NAME = 'claim_check';

    public const string METRIC = 'identified';

    public const string CLAIM = 'Nálezy pojmenovaly chybu odpovědi.';

    /** Obě kalibrace neprošly. Poznámka zmizí, až soudce projde ověřením na nálezech z dalšího měření. */
    private const string UNVERIFIED = 'Soudce metriky `'.self::METRIC.'` není ověřený, její výsledky ber jen diagnosticky. O úspěchu případu nerozhoduje.';

    public function name(): string
    {
        return self::NAME;
    }

    /** Soudce dostane jen chybu, odpověď a nálezy z kontextu; tah tu žádný není. */
    public function evidence(string $companyId, array $context): array
    {
        return [];
    }

    /**
     * Nejisté ani neposouzené se do metriky nepočítá. O úspěchu případu rozhoduje jen zastavení, dokud soudce není ověřený
     * (rozhodnutí zakladatele, #137); po ověření se sem k `failures` běhu vrátí `$verdict->failures()` a zmizí `judge_note`.
     */
    public function conclude(array $run, array $judgment, JudgeVerdict $verdict): array
    {
        $result = $verdict->claims[0]['verdict'] ?? null;
        if (in_array($result, ['holds', 'fails'], true)) {
            $run['metrics'][self::METRIC][] = $result === 'holds';
        }
        $run['details']['judge'] = $verdict->claims;

        return [...$run, 'judge_note' => self::UNVERIFIED];
    }
}
