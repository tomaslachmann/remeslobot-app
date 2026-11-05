<?php

namespace App\Http\Requests\Rooms;

final class RoomAssignmentRequest extends OwnerRoomRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['person_id' => ['required', 'uuid']];
    }
}
