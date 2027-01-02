<?php

namespace App\Domain\Assistant\Subjects\Room;

use App\Domain\Actions\Actor;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaisedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;

/**
 * Oznámení řemeslníkovi v místnosti po vrácení přiřazení (#692, #738): věta o zavřených kartách i karta
 * ke kontrole poptávky jdou touto jednou cestou. Nejde-li oznámení založit, konzument transakci vrátí
 * a událost se zpracuje znovu; klíč od volajícího opakování nezdvojí.
 */
final readonly class RoomReturnNotice
{
    public function __construct(private Proposals $proposals) {}

    public function raise(StoredEvent $event, string $roomId, string $text, string $key, About $about): void
    {
        RaisedProposal::require(
            $this->proposals->raise(Actor::assistant($event->companyId), new RaiseProposal(NoticeType::NAME, RoomSubject::NAME, $roomId, ['text' => $text], $key, about: $about)),
            "Zpráva řemeslníkovi po vrácení přiřazení ({$key})",
        );
    }
}
