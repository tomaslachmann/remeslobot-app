<?php

namespace App\Domain\Assistant\Modes\Origins;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Context\Dossier\Subjects\DossierSubjects;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\ThinkingMode;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\InitiatedBy;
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
        return $this->customersAmong([$turnId]) !== [];
    }

    public function customersAmong(array $turnIds): array
    {
        $ids = array_values(array_filter($turnIds, fn (string $id) => Str::isUuid($id)));

        $customer = $ids === [] ? [] : TurnRecord::query()->whereIn('id', $ids)->where('mode', AssistantMode::Customer->value)->pluck('mode', 'id')->all();

        return array_map(fn (int|string $id) => strtolower((string) $id), array_keys($customer));
    }

    public function fromThinking(string $turnId): bool
    {
        return $this->thinkingAmong([$turnId]) !== [];
    }

    /** Myslící je tah, jehož modul režimu je myslící ({@see ThinkingMode}); podle hodnoty režimu se nevětví. */
    public function thinkingAmong(array $turnIds): array
    {
        $ids = array_values(array_filter($turnIds, fn (string $id) => Str::isUuid($id)));
        $modes = $ids === [] ? [] : TurnRecord::query()->whereIn('id', $ids)->pluck('mode', 'id')->all();
        $thinking = array_filter($modes, fn (mixed $mode) => $this->module($mode) instanceof ThinkingMode);

        return array_map(fn (int|string $id) => strtolower((string) $id), array_keys($thinking));
    }

    public function conversationOwner(string $turnId): ?string
    {
        $owner = Str::isUuid($turnId)
            ? TurnRecord::query()->whereKey($turnId)->where('mode', AssistantMode::Tradesman->value)->value('subject_id')
            : null;

        return is_string($owner) ? strtolower($owner) : null;
    }

    public function jobOf(string $turnId): ?string
    {
        $turn = Str::isUuid($turnId) ? TurnRecord::query()->find($turnId, ['id', 'mode', 'subject_type', 'subject_id']) : null;

        return $turn !== null && $this->module($turn->mode) instanceof ThinkingMode
            ? app(DossierSubjects::class)->find($turn->subject_type)?->jobId($turn->subject_id)
            : null;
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
