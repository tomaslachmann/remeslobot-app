<?php

namespace App\Domain\Assistant\Budget;

use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Modes\TurnMode;
use InvalidArgumentException;

/**
 * Rozpočet tahu v penězích (#1273, varianta B z #1272, obdoba `maxBudgetUsd` v Agent SDK): kolik smí jeden tah
 * stát v mikro-USD, než se model zavolá znovu. Smyčka ho čte před každým voláním modelu ({@see TurnLoop}) proti
 * součtu útraty tahu (`assistant_turns.cost_microusd`); vyčerpaný rozpočet ukončí tah zálohou
 * {@see FallbackReason::TurnBudget}. Hlídá se před voláním, takže tah smí rozpočet přetáhnout o cenu posledního volání.
 *
 * Rozpočet patří k režimu ({@see TurnMode::turnBudget()}). Výši po režimech nenavrhujeme od stolu: vezme se
 * z `cost_microusd` po zkoušce fáze 2 jako několikanásobek běžného tahu režimu. Do té doby mají všechny režimy
 * štědrou výchozí hodnotu ({@see generous()}, {@see GenerousTurnBudget}).
 */
final readonly class TurnBudget
{
    /**
     * Štědrá výchozí hodnota (#1273: „do té doby štědrá výchozí hodnota“), 0,50 USD za tah; číslo je odhad
     * implementace, ne měření. Běžný tah na Haiku stojí řádově tisíciny USD a pojistka 20 volání s kontextem
     * 30 000 tokenů kolem 0,06 USD, takže poctivá práce na rozpočet nenarazí; zastaví až tah, který utrácí řádově víc.
     */
    public const int GENEROUS_MICROUSD = 500_000;

    public function __construct(public int $microusd)
    {
        if ($microusd <= 0) {
            throw new InvalidArgumentException('Rozpočet tahu musí být kladný.');
        }
    }

    public static function generous(): self
    {
        return new self(self::GENEROUS_MICROUSD);
    }

    /** Je rozpočet s útratou tahu `$spentMicrousd` vyčerpaný? Na rozpočtu přesně už ano: další volání by ho přetáhlo. */
    public function exhaustedBy(int $spentMicrousd): bool
    {
        return $spentMicrousd >= $this->microusd;
    }
}
