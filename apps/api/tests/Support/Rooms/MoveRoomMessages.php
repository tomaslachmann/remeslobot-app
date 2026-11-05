<?php

namespace Tests\Support\Rooms;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Rooms\MoveMessages;
use App\Domain\Rooms\Room;

/** Testovací volající sdíleného přesunu pro navazující sloučení místností. */
final readonly class MoveRoomMessages implements Action, Free
{
    public function __construct(public string $from, public string $to) {}

    public function handle(ActionContext $context): array
    {
        MoveMessages::between($context, AggregateLookup::find(Room::class, $this->from), AggregateLookup::find(Room::class, $this->to));

        return [];
    }
}
