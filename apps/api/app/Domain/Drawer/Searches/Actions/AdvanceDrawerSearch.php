<?php

namespace App\Domain\Drawer\Searches\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Drawer\Searches\DrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearchState;

/**
 * Posune hledání v šuplíku (#896): za běhu zapíše, kde Bára zrovna hledá (`$statusText`), na
 * konci její větu (`$sentence`) a stav. Hledání, které už skončilo, nechá být a vrátí, jak
 * skončilo: opakovaný nebo pozdní zápis odpověď, kterou řemeslník už vidí, nepřepíše.
 *
 * Věta i text stavu můžou jmenovat lidi a jako vstup příkazu jsou i v `action_invocations.input`,
 * bez vazby na člověka (ADR 0040).
 * TODO(#296): výmaz člověka rediguje i odpovědi hledání a vstupy téhle akce.
 * TODO(#845): s nástrojem `answer_search` ponese odpověď i záznamy pod větou.
 *
 * Třída rizika: zápis bez dopadu ven (`Free`); strana zákazníka do šuplíku řemeslníka nesahá
 * nikdy (`CustomerNever`).
 */
final readonly class AdvanceDrawerSearch implements Action, CustomerNever, Free
{
    public function __construct(
        public string $searchId,
        /** Tah, který hledání posouvá; `null`, když ho dorovnává čtení po tahu, který skončil bez zápisu. */
        public ?string $turnId,
        public DrawerSearchState $state,
        public ?string $statusText = null,
        public ?string $sentence = null,
    ) {}

    /** Bára napsala, kde zrovna hledá. */
    public static function status(string $searchId, string $turnId, string $text): self
    {
        return new self($searchId, $turnId, DrawerSearchState::Searching, statusText: $text);
    }

    /** Hledání skončilo větou Báry, bez záznamů pod ní. */
    public static function settled(string $searchId, ?string $turnId, DrawerSearchState $state, string $sentence): self
    {
        return new self($searchId, $turnId, $state, sentence: $sentence);
    }

    public function handle(ActionContext $context): array
    {
        $search = LockedAggregate::find(DrawerSearch::class, $this->searchId);

        if ($search->state === DrawerSearchState::Searching) {
            $search->fill([
                'turn_id' => $this->turnId ?? $search->turn_id,
                'state' => $this->state,
                'status_text' => $this->statusText ?? $search->status_text,
                'answer' => $this->sentence === null ? null : ['sentence' => $this->sentence, 'records' => []],
            ])->save();
        }

        return ['state' => $search->state->value];
    }
}
