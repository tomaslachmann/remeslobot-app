<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Assistant\Context\TurnContext;

/**
 * Co režim sám přidá do kontextu tahu ({@see TurnMode::context()}, návrh §1.2): za firmu ve vrstvě 4
 * a kolem popisu subjektu ve vrstvě 5. {@see TurnContext} části jen skládá a podle režimu se nevětví.
 * Ve vrstvě 5 stojí pokyny před popisem subjektu a data za ním (review #449).
 */
final readonly class ModeContext
{
    /**
     * @param  list<string>  $company  za firmou ve vrstvě 4 (stabilní prefix), třeba scénář
     * @param  list<string>  $beforeSubject  ve vrstvě 5 před popisem subjektu: pokyny, třeba věta o začátku odpovědi
     * @param  list<string>  $afterSubject  ve vrstvě 5 za popisem subjektu: data, třeba složka myslícího tahu
     */
    public function __construct(
        public array $company = [],
        public array $beforeSubject = [],
        public array $afterSubject = [],
    ) {}

    /** Režim, který do kontextu nic nepřidává. */
    public static function none(): self
    {
        return new self;
    }
}
