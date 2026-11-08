<?php

namespace App\Domain\Rooms;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Místnost (CONTEXT: Místnost): veškerá komunikace s jedním člověkem napříč zakázkami
 * a kanály, bez ohledu na jeho roli. Člověk má nejvýš jednu. Místnost bez člověka patří
 * zprávě ze skrytého nebo neplatného čísla, nebo rozhovoru u poskytovatele
 * (`conversation_key`, třeba jeden hovor).
 *
 * @property string $id
 * @property string $company_id
 * @property string|null $person_id
 * @property string|null $assigned_room_id
 * @property string|null $assigned_at
 * @property string|null $assignment_returned_at
 * @property string|null $assignment_return_settled_at
 * @property string|null $conversation_key
 */
final class Room extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'rooms';

    protected $guarded = [];

    /**
     * @return HasMany<RoomMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(RoomMessage::class);
    }
}
