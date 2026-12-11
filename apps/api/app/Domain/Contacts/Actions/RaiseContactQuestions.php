<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Contacts\Contacts;

/**
 * Bára položí otázku „soukromý i zákazník“ jednou (#1571, příběhy 74 a 45): tah řemeslníka si nezodpovězené, dosud
 * nepoložené otázky svého člena vezme do kontextu a tahle akce je označí tahem `$turnId`. Další tahy je už nedostanou,
 * takže bez odpovědi se nic nemění a nic se nepřipomíná. Odpověď zapíše {@see ResolveContactConflict}.
 *
 * Vstup ani výsledek nejmenují člověka (jen člen, tah a počet), takže nic neprozradí, koho má člen v soukromých
 * kontaktech. Běží v `UserContext` člena (RLS otázek) a jen za něj: řemeslník sám, nebo Bára za něj.
 */
final readonly class RaiseContactQuestions implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $userId, public string $turnId) {}

    public function handle(ActionContext $context): array
    {
        Contacts::lock();
        if (! $context->actor->actsForUser() || $context->actor->id !== $this->userId || Contacts::memberId() !== $this->userId) {
            throw new Rejection('member_only', 'Otázky položí jen jejich řemeslníkovi.');
        }
        $raised = Contacts::toRaise($this->userId, $this->turnId)->whereNull('raised_turn_id')->update(['raised_turn_id' => $this->turnId]);

        return ['raised' => $raised];
    }
}
