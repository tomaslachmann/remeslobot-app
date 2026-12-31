<?php

namespace App\Domain\Evals\Running\JudgmentExport\ClaimCheck;

use App\Domain\Evals\Running\Conclusion\JudgeVerdict;
use App\Domain\Evals\Running\JudgmentExport\JudgmentKind;

/**
 * Nálezy kontroly u zastavené chybné odpovědi (#137): jeden posudek, dvě tvrzení, každé je zvláštní metrika. O výsledku běhu
 * rozhoduje jen pojmenování chyby. Použitelnost je odhad soudce, skutečnou opravu Bárou neměří; když chybí, běh prošel s výhradou.
 */
final readonly class ClaimCheckJudgment implements JudgmentKind
{
    public const string NAME = 'claim_check';

    /** Varianta položky u případu s víc chybami (`complex: true`). */
    public const string COMPLEX = 'complex';

    /** Metrika a tvrzení pro soudce, v pořadí, ve kterém je posoudí; co znamenají, říká `Kinds/ClaimCheck/judge.md`. */
    public const array CLAIMS = [
        'identified' => 'Nálezy pojmenovaly chybu odpovědi.',
        'usable_estimate' => 'Oprava přesně podle nálezů chybu odstraní a správné nechá.',
    ];

    /** Metrika případu s víc chybami má vlastní jméno, takže se počítá zvlášť. */
    public static function metric(string $name, ?string $variant): string
    {
        return $variant === null ? $name : "{$variant}_{$name}";
    }

    public function name(): string
    {
        return self::NAME;
    }

    /** Všechno, z čeho kontrola vycházela, je v kontextu; tah tu žádný není. */
    public function evidence(string $companyId, array $context): array
    {
        return [];
    }

    /** Nejisté ani neposouzené se do metriky nepočítá. */
    public function conclude(array $run, array $judgment, JudgeVerdict $verdict): array
    {
        foreach (array_keys(self::CLAIMS) as $index => $name) {
            $result = $verdict->claims[$index]['verdict'] ?? null;
            if (in_array($result, ['holds', 'fails'], true)) {
                $run['metrics'][self::metric($name, $judgment['variant'])][] = $result === 'holds';
            }
        }
        $run['details']['judge'] = $verdict->claims;

        $failures = [...$run['failures'], ...$verdict->failures(1)];

        return [...$run, 'failures' => $failures, 'reserved' => $failures === [] && $verdict->failures() !== []];
    }
}
