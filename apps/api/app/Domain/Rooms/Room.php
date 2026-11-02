<?php

namespace App\Domain\Rooms;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Místnost (CONTEXT: Místnost): veškerá komunikace s jedním člověkem napříč zakázkami
 * a kanály. Člověk má nejvýš jednu. Místnost bez člověka patří jedné zprávě ze skrytého
 * nebo neplatného čísla.
 *
 * @property string $id
 * @property string $company_id
 * @property string|null $person_id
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
