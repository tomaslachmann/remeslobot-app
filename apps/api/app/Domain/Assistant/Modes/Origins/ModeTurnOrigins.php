<?php

namespace App\Domain\Assistant\Modes\Origins;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\ThinkingMode;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\InitiatedBy;
use Closure;
use Illuminate\Support\Str;

/**
 * Původ návrhu podle režimu tahu, který ho založil ({@see TurnMode::proposalOrigin()}), režim
 * tahu pro podnět po předání a po odpovědi, vlastník rozhovoru tahu a kam patří výsledek karty. Čte `assistant_turns` hlavním spojením pod
 * RLS firmy z kontextu (provedení návrhu, konzumenti podnětů a záznamů rozhovoru).
 */
final readonly class ModeTurnOrigins implements TurnOrigins
{
    public function __construct(private TurnModes $modes) {}

    public function allowed(string $turnId): ?InitiatedBy
    {
        return $this->moduleOf($turnId)?->proposalOrigin();
    }

    public function fromCustomer(string $turnId): bool
    {
        return $this->customerAmong([$turnId]) !== [];
    }

    public function customerAmong(array $turnIds): array
    {
        return self::idsWhere($turnIds, fn (mixed $mode) => $mode === AssistantMode::Customer);
    }

    public function fromThinking(string $turnId): bool
    {
        return $this->thinkingAmong([$turnId]) !== [];
    }

    /** Myslící je tah, jehož modul režimu je myslící ({@see ThinkingMode}); podle hodnoty režimu se nevětví. */
    public function thinkingAmong(array $turnIds): array
    {
        return self::idsWhere($turnIds, fn (mixed $mode) => $this->module($mode) instanceof ThinkingMode);
    }

    /**
     * Tahy z `$turnIds`, jejichž uložený režim splní `$matches`, jedním dotazem; model režim přetypuje na AssistantMode
     * (cast i v `pluck`), proto se porovnává s případem výčtu.
     *
     * @param  list<string>  $turnIds
     * @param  Closure(mixed): bool  $matches
     * @return list<string> ID malými písmeny
     */
    private static function idsWhere(array $turnIds, Closure $matches): array
    {
        $ids = array_values(array_filter($turnIds, fn (string $id) => Str::isUuid($id)));
        $modes = $ids === [] ? [] : TurnRecord::query()->whereIn('id', $ids)->pluck('mode', 'id')->all();

        return array_map(fn (int|string $id) => strtolower((string) $id), array_keys(array_filter($modes, $matches)));
    }

    public function conversationOwner(string $turnId): ?string
    {
        $owner = Str::isUuid($turnId)
            ? TurnRecord::query()->whereKey($turnId)->where('mode', AssistantMode::Tradesman->value)->value('subject_id')
            : null;

        return is_string($owner) ? strtolower($owner) : null;
    }

    public function outcomeGoesToDecider(string $turnId): bool
    {
        return $this->moduleOf($turnId)?->cardOutcomeGoesToDecider() === true;
    }

    private function moduleOf(string $turnId): ?TurnMode
    {
        return $this->module(Str::isUuid($turnId) ? TurnRecord::query()->whereKey($turnId)->value('mode') : null);
    }

    /** Modul režimu z uloženého režimu tahu; model režim přetypuje na AssistantMode (cast i v `pluck`), jiná hodnota modul nemá. */
    private function module(mixed $mode): ?TurnMode
    {
        return $mode instanceof AssistantMode ? $this->modes->find($mode->value) : null;
    }
}
