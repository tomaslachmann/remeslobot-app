<?php

namespace App\Domain\Assistant\Modes\Watcher\Cards;

use App\Domain\Company\Company;
use App\Domain\Proposals\Actions\RestoreProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\DecisionCardType;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\Config;

/**
 * Denní strop karet Hlídače (#248). Zakladatel 18. 11. 2026 výběrem, doslova: „Denní strop karet, např. 5
 * (Recommended)“. Karty, které Hlídač sám založí řemeslníkovi, mají denní strop, zbytek jde do večerní porady.
 * Je to pojistka, ne pravidlo, kdy se ozvat.
 *
 * Karta je návrh druhu, který čeká na rozhodnutí řemeslníka ({@see DecisionCardType}), založený myslícím tahem
 * ({@see TurnOrigins::thinkingAmong()}), i z porady. Oznámení se nepočítá a karty, které zakládá kód bez tahu
 * („Poslat i tak“, „Poslat znovu?“, víkendové připomínky, otázky z termínů), taky ne (rozhodnutí orchestrátora 22. 11.
 * 2026). Nástupce karty (`supersedes_id`) kartu nepřidává a obnovená otázka ({@see RestoreProposal}) je tatáž karta
 * (stejný tah, obsah i vznik), počítá se jednou. Den je kalendářní den firmy podle vzniku karty. Strop vynucuje {@see DailyCardCap} tam, kde karta
 * vzniká. Večerní uzávěrka („3 až 5 věcí k potvrzení“, #76) je tím omezená taky: nad stropem karty nezakládá
 * a zbytek řekne v uzávěrce oznámením. Čte v `CompanyContext::run()` volajícího.
 */
final readonly class DailyCards
{
    public function __construct(private TurnOrigins $origins, private ProposalTypes $types) {}

    /** Strop karet na firmu a den (`assistant.cards.company_daily`). */
    public static function cap(): int
    {
        return Config::integer('assistant.cards.company_daily');
    }

    /** Kolik karet Hlídač ve firmě založil v den firmy `$date`. */
    public function on(LocalDate $date): int
    {
        $day = Company::current()->timezone->days($date, $date);
        $cards = array_map(fn (ProposalType $type) => $type->name(), array_filter($this->types->all(), fn (ProposalType $type) => $type instanceof DecisionCardType));
        // Obnovená otázka je nový řádek se stejným tahem, obsahem i vznikem jako stažená původní: jedna karta.
        $turns = Proposal::query()
            ->whereNotNull('turn_id')
            ->whereNull('supersedes_id')
            ->whereIn('type', array_values($cards))
            ->where('created_at', '>=', $day->start)
            ->where('created_at', '<', $day->end)
            ->distinct()
            ->get(['turn_id', 'payload_hash', 'created_at'])
            ->map(fn (Proposal $card) => strtolower((string) $card->turn_id))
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
