<?php

namespace App\Http\Requests\Rooms;

use App\Domain\People\ReplyMode;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Režim člověka místnosti, který řemeslník zapnul: `normal`, nebo `silent` („mluvím jen já“, #182). */
final class RoomReplyModeRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['reply_mode' => ['required', Rule::enum(ReplyMode::class)]];
    }

    public function mode(): ReplyMode
    {
        return ReplyMode::from($this->string('reply_mode')->value());
    }
}
