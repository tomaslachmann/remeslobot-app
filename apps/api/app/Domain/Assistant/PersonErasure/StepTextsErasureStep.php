<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Assistant\PersonErasure\Actions\EraseLateEntries;
use App\Domain\Assistant\References\PersonTurns;
use App\Domain\Company\Membership;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\Person;
use App\Domain\Proposals\PersonErasure\ProposalsErasureStep;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Krok výmazu člověka pro deník parťáka (`assistant_steps`, #1569, ADR 0040). Krok drží jen stálé hodnoty a ID, volný text
 * nese jediné pole výsledku: `reason` (proč Bára zprávu znovu neposlala, proč příkaz neprošel). Zmizí u kroků tahů, které
 * s vymazaným pracovaly ({@see PersonTurns}), a u kroků jeho karet (`proposals.erased_at` z {@see ProposalsErasureStep}, proto
 * krok běží po něm). Krok sám zůstává: kdy, co a s jakým výsledkem Bára udělala, je stopa bez osobních údajů.
 *
 * TODO(#1570): týž text zůstává ve vstupu příkazu `RecordStep`.
 */
final readonly class StepTextsErasureStep implements ErasureStep, LocksBeforeErasure
{
    private const string REASON = 'reason';

    public function __construct(private PersonTurns $turns) {}

    public function name(): string
    {
        return 'assistant_step_texts';
    }

    public function lock(ActionContext $context, array $personIds): void
    {
        self::steps($this->turns->of($personIds), [])->orderBy('id')->lockForUpdate()->pluck('id');
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        self::clear($this->turns->of($personIds));
    }

    /**
     * Totéž u kroků, které zapsaly až po výmazu tahy z období `$started`, tedy ty, které při výmazu běžely
     * ({@see EraseLateEntries}).
     *
     * @param  non-empty-list<string>  $personIds
     */
    public function eraseLate(array $personIds, InvocationPeriod $started): void
    {
        self::clear(array_values(array_filter($this->turns->of($personIds), $started->covers(...))));
    }

    /** @param  list<string>  $turns */
    private static function clear(array $turns): void
    {
        self::steps($turns, self::erasedCards())->update(['result' => DB::raw("result - '".self::REASON."'")]);
    }

    /**
     * Kroky s textem, které patří k tahům `$turns` nebo ke kartám `$cards`.
     *
     * @param  list<string>  $turns
     * @param  list<string>  $cards
     */
    private static function steps(array $turns, array $cards): Builder
    {
        return DB::table('assistant_steps')->where('company_id', CompanyContext::active())
            ->whereRaw('jsonb_exists(result, ?)', [self::REASON])
            ->where(fn (Builder $theirs) => $theirs->whereRaw('turn_id = any(cast(? as uuid[]))', ['{'.implode(',', $turns).'}'])
                ->orWhereRaw('proposal_id = any(cast(? as uuid[]))', ['{'.implode(',', $cards).'}']));
    }

    /**
     * Vyprázdněné karty firmy. Kartu z rozhovoru vidí jen jeho vlastník (RLS), proto se čtou v kontextu každého člena.
     *
     * @return list<string>
     */
    private static function erasedCards(): array
    {
        $read = fn (): array => Proposal::query()->whereNotNull('erased_at')->orderBy('id')->pluck('id')->all();
        /** @var list<string> $userIds */
        $userIds = Membership::query()->orderBy('user_id')->pluck('user_id')->all();

        /** @var list<string> */
        return array_values(array_unique(array_merge($read(), ...array_map(fn (string $userId): array => UserContext::run($userId, $read), $userIds))));
    }
}
