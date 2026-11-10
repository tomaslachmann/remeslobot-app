<?php

namespace App\Domain\Drawer\Searches;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Subjects\DrawerSearch\DrawerSearchTurnSubject;
use App\Domain\Drawer\Searches\Actions\AdvanceDrawerSearch;
use App\Domain\Drawer\Searches\Actions\CancelDrawerSearch;
use App\Domain\Drawer\Searches\Actions\StartDrawerSearch;
use App\Support\Tenancy\BelongsToCompany;
use App\Support\Tenancy\BelongsToUser;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Hledání v šuplíku (#896): otázka řemeslníka z lišty v Šuplíku a odpověď Báry, která zůstává
 * tady a do rozhovoru nejde. Patří jen tomu, kdo se ptal: odpověď může nést i to, co si Bára
 * pamatuje jen o něm (zakladatel 10. 11. 2026: „Ano, jen on sám“), takže ji kolega ani vlastník
 * firmy nevidí (RLS `company_user_owner`). Průběh a výsledek mění jen {@see AdvanceDrawerSearch};
 * čte se v kontextu firmy i uživatele.
 *
 * Zakládá ho {@see StartDrawerSearch} (#848), ruší {@see CancelDrawerSearch} (#924).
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
    use BelongsToCompany, BelongsToUser, HasUuids;

    protected $table = 'drawer_searches';

    protected $guarded = [];

    /** Čas s mikrosekundami. */
    protected $dateFormat = 'Y-m-d H:i:s.uO';

    /**
     * Hledání, jak ho má řemeslník vidět. Tah, který jádro ukončilo poslední pojistkou
     * (`AssistantTurns::lastResort()`), k hledání nic nezapsal a zůstalo by „hledá“ navždy: když
     * tah téhle otázky už skončil, dostane řemeslník větu, ať to zkusí říct jinak. Zrušené hledání
     * nechá být. Volá ho čtení stavu hledání (`GET …/drawer/searches/{search}`), v kontextu firmy
     * a vlastníka hledání.
     */
    public function caughtUp(): self
    {
        if ($this->state !== DrawerSearchState::Searching || $this->cancelled_at !== null || ! $this->turnEnded()) {
            return $this;
        }
        app(Actions::class)->run(Actor::assistantFor($this->company_id, $this->user_id)->under(VerdictCeiling::freeOnly()), AdvanceDrawerSearch::failed($this->id, null));

        return $this->refresh();
    }

    /**
     * Otázky, které tah ještě nevzal, když kurzor tahů řemeslníka stojí na hledání `$cursorId`: ty
     * položené po něm, v pořadí čas a ID. Když kurzor není (žádný tah ještě neskončil) nebo hledání
     * pod ním už není (smazaný řádek), není pořadí s čím porovnat a čekají ty, které pořád hledají:
     * hotových se Bára neptá znovu a nové nezůstanou viset. Zrušené si vyřadí volající. Volá se
     * v kontextu firmy a vlastníka hledání.
     *
     * @return Builder<self>
     */
    public static function waitingAfter(?string $cursorId): Builder
    {
        return Str::isUuid($cursorId) && self::query()->whereKey($cursorId)->exists()
            ? self::query()->whereRaw('(created_at, id) > (select created_at, id from drawer_searches where id = ?)', [$cursorId])
            : self::query()->where('state', DrawerSearchState::Searching);
    }

    /** Vzal už tuhle otázku tah, který skončil? Mezi těmi, které na tah teprve čekají, už není. */
    private function turnEnded(): bool
    {
        $cursor = app(AssistantTurns::class)->unansweredRange($this->company_id, DrawerSearchTurnSubject::NAME, $this->user_id, AssistantMode::DrawerSearch)['after_input_id'];

        return ! self::waitingAfter($cursor)->whereKey($this->id)->exists();
    }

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
