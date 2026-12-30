<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\History;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;

/** Doplní zprávě ze seedu tvrzení, která by u ní v provozu byla z tahu: seed ji zakládá jen z hotového textu. */
final readonly class RecordSeedClaims implements Action, ConcernsCustomer, ConfirmUntilGranted, WithoutArea
{
    /** @param  list<array<string, string>>  $claims */
    public function __construct(public string $messageId, public array $claims) {}

    public function customerId(): ?string
    {
        return RoomCustomer::ofMessage($this->messageId);
    }

    public function handle(ActionContext $context): array
    {
        LockedAggregate::find(RoomMessage::class, $this->messageId)->forceFill(['claims' => $this->claims])->save();

        return [];
    }
}
