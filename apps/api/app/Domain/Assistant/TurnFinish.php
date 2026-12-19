<?php

namespace App\Domain\Assistant;

use App\Domain\Assistant\Internal\ReturnedAnswer;
use App\Domain\Assistant\Internal\TurnAnswer;
use App\Domain\Assistant\Internal\TurnLoop;
use App\Domain\Assistant\Modes\TurnMode;

/**
 * Co režim udělal s koncem tahu ({@see TurnMode::finish()}): předal, co předat měl ({@see done()}),
 * předat to nemůže a tah skončí zálohou s důvodem ({@see fallBack()}), odpověď vrátil Báře
 * s výtkou, ať ji napíše znovu ({@see retry()}, #923), nebo chce odpověď podle schématu nástroje
 * na odpověď ({@see answer()}, #1068). Kolikrát vracet, rozhoduje režim ({@see TurnEnd::$returned});
 * jádro pokračuje rozhovorem, podle režimu se nevětví a další pokusy drží pevným stropem
 * ({@see TurnLoop::MAX_RETURNED_ANSWERS}), vynucenou odpověď nejvýš jednou za tah.
 */
final readonly class TurnFinish
{
    private function __construct(
        public ?FallbackReason $fallback = null,
        public ?string $retry = null,
        public bool $answer = false,
        private FallbackReason $exhausted = FallbackReason::RetryLimit,
        public bool $namedOnly = false,
    ) {}

    public static function done(): self
    {
        return new self;
    }

    public static function fallBack(FallbackReason $reason): self
    {
        return new self(fallback: $reason);
    }

    /**
     * `$rebuke` dostane Bára jako další zprávu tahu: co v odpovědi neprošlo a jak ji napsat. `$exhausted` je záloha,
     * když další pokus jádro nepustí ({@see withoutRetry()}): výchozí strop vrácených odpovědí, vlastní důvod má
     * třeba odpověď, která neskončila řádně ({@see UnfinishedReply}, #1712).
     *
     * `$namedOnly` říká ten, kdo odpověď vrací: výtka vrací jen tvrzení, která jmenuje (nález kontroly odpovědi
     * řemeslníkovi), a jádro k ní přidá, co zůstává, a kroky tahu z deníku ({@see ReturnedAnswer}, #1717). Výtka,
     * která vrací celou odpověď (useknutá, prázdná, latinka, odpověď mimo nástroj), jde Báře beze změny.
     */
    public static function retry(string $rebuke, FallbackReason $exhausted = FallbackReason::RetryLimit, bool $namedOnly = false): self
    {
        return new self(retry: $rebuke, exhausted: $exhausted, namedOnly: $namedOnly);
    }

    /** Tentýž konec s výtkou doplněnou o `$sentence`; ostatní konce zůstanou. */
    public function extended(string $sentence): self
    {
        return $this->retry === null ? $this : new self(retry: "{$this->retry} {$sentence}", exhausted: $this->exhausted, namedOnly: $this->namedOnly);
    }

    /**
     * Odpověď bez nástroje režim předat nemůže, nástrojem na odpověď ({@see TurnMode::answerTool()}) ano:
     * jádro zopakuje volání modelu bez nástrojů se schématem odpovědi toho nástroje a JSON provede jako
     * jeho volání ({@see TurnAnswer}). Když vynucená odpověď nevyjde nebo ji režim zase nepřijme, tah
     * skončí zálohou `$otherwise`: je v {@see $fallback}, takže konec, který jádro dál nevynucuje, je záloha
     * sám. Jádro vynucenou odpověď neopakuje.
     */
    public static function answer(FallbackReason $otherwise): self
    {
        return new self(fallback: $otherwise, answer: true);
    }

    /**
     * Tentýž konec, když další pokus jádro nepustí: výtka skončí zálohou, kterou nese ({@see retry()}). Ostatní
     * konce zůstanou; vynucená odpověď zálohu nese ({@see answer()}).
     */
    public function withoutRetry(): self
    {
        return $this->retry !== null ? self::fallBack($this->exhausted) : $this;
    }
}
