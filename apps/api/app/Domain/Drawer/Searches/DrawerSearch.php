<?php

namespace App\Domain\Drawer\Searches;

use App\Domain\Drawer\Searches\Actions\AdvanceDrawerSearch;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Hledání v šuplíku (#896): otázka řemeslníka z lišty v Šuplíku a odpověď Báry, která zůstává
 * tady a do rozhovoru nejde. Průběh a výsledek mění jen {@see AdvanceDrawerSearch}; čte se
 * v kontextu firmy.
 *
 * TODO(#848): hledání zakládá a ruší API (`StartDrawerSearch`, `CancelDrawerSearch`).
 *
 * @property string $id
 * @property string $company_id
 * @property string $user_id
 * @property string $question
 * @property string|null $section jméno přihrádky, odkud otázka přišla; `null` = celý šuplík
 * @property string|null $turn_id tah, který hledání naposledy posunul
 * @property DrawerSearchState $state
 * @property string|null $status_text kde Bára zrovna hledá, jejími slovy
 * @property array{sentence: string, records: list<array<string, mixed>>}|null $answer
 * @property CarbonImmutable|null $cancelled_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
final class DrawerSearch extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'drawer_searches';

    protected $guarded = [];

    /** Čas s mikrosekundami. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    protected function casts(): array
    {
        return [
            'state' => DrawerSearchState::class,
            'answer' => 'array',
            'cancelled_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
