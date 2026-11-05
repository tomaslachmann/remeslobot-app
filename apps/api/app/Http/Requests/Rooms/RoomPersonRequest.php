<?php

namespace App\Http\Requests\Rooms;

final class RoomPersonRequest extends OwnerRoomRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:255']];
    }
}
