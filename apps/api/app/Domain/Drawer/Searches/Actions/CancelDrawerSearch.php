<?php

namespace App\Domain\Drawer\Searches\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Drawer\Searches\DrawerSearch;
use App\Domain\Drawer\Searches\DrawerSearchState;
use Carbon\CarbonImmutable;

/**
 * Řemeslník hledání zrušil křížkem v liště (#924): hledání skončí `cancelled` a jeho běžící tah se
 * zastaví, bez odpovědi a bez dalšího volání modelu. Hledání, které mezitím skončilo, nechá být:
 * odpověď, kterou Bára podala, zůstane. Hledání vidí jen ten, kdo se ptal (RLS
 * `company_user_owner`), takže kolega i cizí firma dostanou 404.
 *
 * Třída rizika: zápis bez dopadu ven (`Free`); strana zákazníka do šuplíku řemeslníka nesahá nikdy
 * (`CustomerNever`).
 */
final readonly class CancelDrawerSearch implements Action, CustomerNever, Free
{
    public function __construct(public string $searchId) {}

    public function handle(ActionContext $context): array
    {
        $search = LockedAggregate::find(DrawerSearch::class, $this->searchId);

        if ($search->state === DrawerSearchState::Searching) {
            $search->state = DrawerSearchState::Cancelled;
            $search->cancelled_at = CarbonImmutable::now();
            $search->save();
            app(AssistantTurns::class)->cancel($context->companyId(), DrawerSearchTurnSubject::NAME, $search->user_id, $search->id);
        }

        return ['state' => $search->state->value];
    }
}
