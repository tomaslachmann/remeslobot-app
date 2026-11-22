<?php

namespace App\Domain\Assistant\Modes\Watcher\Cards;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Modes\Watcher\Cards\Actions\DeferCardToBriefing;
use App\Domain\Company\Company;
use App\Domain\Proposals\TurnCardCap;
use App\Domain\Proposals\TurnOrigins;
use App\Support\Database\TransactionLock;

/**
 * Denní strop karet z myšlení ({@see DailyCards}, #248) tam, kde karta vzniká: platí natvrdo pro všechny karty Hlídače
 * včetně porad (rozhodnutí orchestrátora 22. 11. 2026). Tah na plném stropu proběhne dál: šablonu zákazníkovi,
 * oznámení, úsudek nad „Poslat znovu?“ i úpravu zápisu smí, jen kartu ne. Odmítnutou kartu dostane nejbližší čekající
 * večerní porada ({@see DeferCardToBriefing}), doslova „zbytek jde do večerní porady“. Tah řemeslníka strop nemá:
 * kartu tam chce řemeslník v rozhovoru.
 */
final readonly class DailyCardCap implements TurnCardCap
{
    /** Kdo podnět odmítnuté karty sloučil (`CueUpdated.guard`). */
    public const string NAME = 'card_cap';

    /** Text pro model, když karta nad stropem nevznikla. TODO(#746): texty pro model se ladí s evaly. */
    public const string FULL = 'Dnešní strop karet pro řemeslníka je plný, karta nevznikla. Věc dostane nejbližší večerní porada; když jsi právě ve večerní poradě, řekni ji řemeslníkovi v uzávěrce oznámením.';

    public function __construct(private TurnOrigins $origins, private DailyCards $cards, private Actions $actions) {}

    public function admit(string $turnId, ActionContext $context): void
    {
        if (! $this->origins->fromThinking($turnId)) {
            return;
        }
        // Počítá a zakládá se v jedné transakci pod zámkem firmy: druhý souběžný tah počká a pátou kartu už uvidí.
        TransactionLock::acquire('watcher_daily_cards', $context->companyId());
        if ($this->cards->full(Company::current()->today())) {
            throw new Rejection(self::CODE, self::FULL);
        }
    }

    public function overflow(Actor $actor, string $turnId): void
    {
        $this->actions->run($actor, new DeferCardToBriefing($turnId), DeferCardToBriefing::sourceRef($turnId));
    }
}
