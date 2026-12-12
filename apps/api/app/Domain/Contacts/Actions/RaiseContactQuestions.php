<?php

namespace App\Domain\Contacts\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Contacts\Contacts;

/**
 * Bára položí otázku „soukromý i zákazník“ jednou (#1571, příběhy 74 a 45): tah řemeslníka dostane nezodpovězené, dosud
 * nepoložené otázky svého člena s pokynem se zeptat a po zaznamenané odpovědi je tahle akce označí tahem `$turnId`.
 * Další tahy je už s pokynem nedostanou, takže bez odpovědi se nic nemění a nic se nepřipomíná. Odpověď zapíše
 * {@see ResolveContactConflict}.
 *
 * Označí prvních `$limit` podle pořadí, ve kterém je pokyn ukazuje (`Contacts::pendingQuestions()`). Otázka, která
 * přibude během tahu za kratším seznamem, se označí taky, přestože ji tah neviděl: Bára ji pak dostane jen jako data
 * (okraj, synchronizace běží zřídka). Vstup ani výsledek nejmenují člověka (jen člen, tah, strop a počet), takže nic
 * neprozradí, koho má člen v soukromých kontaktech. Běží v `UserContext` člena (RLS otázek) a jen za něj: řemeslník
 * sám, nebo Bára za něj.
 */
final readonly class RaiseContactQuestions implements Action, CustomerNever, FreeForUser
{
    public function __construct(public string $userId, public string $turnId, public int $limit) {}

    public function handle(ActionContext $context): array
    {
        Contacts::lock();
        if (! $context->actor->actsForUser() || $context->actor->id !== $this->userId || Contacts::memberId() !== $this->userId) {
            throw new Rejection('member_only', 'Otázky položí jen jejich řemeslníkovi.');
        }
        $ids = Contacts::unraised($this->userId)->orderBy('id')->limit($this->limit)->pluck('id')->all();
        $raised = Contacts::unraised($this->userId)->whereIn('id', $ids)->update(['raised_turn_id' => $this->turnId]);

        return ['raised' => $raised];
    }
}
