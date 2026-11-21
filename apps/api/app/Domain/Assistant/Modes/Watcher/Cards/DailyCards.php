<?php

namespace App\Domain\Assistant\Modes\Watcher\Cards;

use App\Domain\Company\Company;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\Config;

/**
 * Denní strop karet Hlídače (#248). Zakladatel 18. 11. 2026 výběrem, doslova: „Denní strop karet, např. 5
 * (Recommended)“. Karty, které Hlídač sám založí řemeslníkovi, mají denní strop, zbytek jde do večerní porady.
 * Je to pojistka, ne pravidlo, kdy se ozvat.
 *
 * Karta je návrh, který založil myslící tah ({@see TurnOrigins::thinkingAmong()}), i z porady. Oznámení
 * ({@see NoticeType}) se nepočítá a otázka „Poslat i tak“ nad stropem zpráv taky ne, protože ji zakládá kód bez tahu
 * (rozhodnutí orchestrátora 22. 11. 2026). Den je kalendářní den firmy podle vzniku karty.
 *
 * Strop drží dvě vrstvy: stráž podnětů `company_daily_cards` sloučí nad stropem podnět do večerní porady a krok
 * brány `card_cap` odmítne další kartu i uprostřed tahu a v poradě. Večerní uzávěrka („3 až 5 věcí k potvrzení“,
 * #76) je tím omezená taky: nad stropem nové karty nezakládá a zbytek řekne v uzávěrce oznámením.
 * Čte v `CompanyContext::run()` volajícího.
 */
final readonly class DailyCards
{
    public function __construct(private TurnOrigins $origins) {}

    /** Strop karet na firmu a den (`assistant.cues.company_daily_cards`). */
    public static function cap(): int
    {
        return Config::integer('assistant.cues.company_daily_cards');
    }

    /** Kolik karet Hlídač ve firmě založil v den firmy `$date`. */
    public function on(LocalDate $date): int
    {
        $day = Company::current()->timezone->days($date, $date);
        /** @var list<string> $turns */
        $turns = Proposal::query()
            ->whereNotNull('turn_id')
            ->where('type', '<>', NoticeType::NAME)
            ->where('created_at', '>=', $day->start)
            ->where('created_at', '<', $day->end)
            ->pluck('turn_id')
            ->filter(fn (mixed $id) => is_string($id))
            ->map(fn (string $id) => strtolower($id))
            ->values()
            ->all();
        $thinking = $this->origins->thinkingAmong(array_values(array_unique($turns)));

        return count(array_filter($turns, fn (string $id) => in_array($id, $thinking, true)));
    }

    /** Je strop karet dne `$date` plný? */
    public function full(LocalDate $date): bool
    {
        return $this->on($date) >= self::cap();
    }
}
