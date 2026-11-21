<?php

namespace App\Domain\Assistant\Gate\CardCap;

use App\Domain\Assistant\Gate\GateCall;
use App\Domain\Assistant\Gate\GateStep;
use App\Domain\Assistant\Gate\StepVerdict;
use App\Domain\Assistant\Modes\ThinkingMode;
use App\Domain\Assistant\Modes\Watcher\Cards\DailyCards;
use App\Domain\Assistant\Tools\TradesmanQuestionTool;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;

/**
 * Krok brány denního stropu karet Hlídače ({@see DailyCards}, #248): v myslícím tahu na plném stropu odmítne otázku
 * řemeslníkovi, i uprostřed tahu a v poradě. Stráž podnětů `company_daily_cards` drží jen to, kdy se tah spustí; tah
 * puštěný pod stropem by jinak mohl založit karet víc. Strop platí natvrdo pro všechny karty Hlídače včetně porad
 * (rozhodnutí orchestrátora 22. 11. 2026). Oznámení řemeslníkovi a nástroje mimo otázky krok pustí bez názoru.
 * Tah řemeslníka strop nemá: kartu tam chce řemeslník v rozhovoru.
 */
final readonly class CardCapStep implements GateStep
{
    /** TODO(#746): text pro model se ladí s evaly. */
    public const string FULL = 'Dnešní strop karet pro řemeslníka je plný, další kartu nezakládej. Ve večerní poradě to řekni v uzávěrce oznámením, jinak to nech na večerní poradu.';

    public function __construct(private DailyCards $cards) {}

    public function name(): string
    {
        return 'card_cap';
    }

    public function decide(GateCall $call): StepVerdict
    {
        if (! $call->mode instanceof ThinkingMode || ! $call->tool() instanceof TradesmanQuestionTool) {
            return StepVerdict::pass();
        }

        return CompanyContext::run($call->turn->companyId, fn (): bool => $this->cards->full(Company::current()->today()))
            ? StepVerdict::reject(self::FULL)
            : StepVerdict::pass();
    }
}
