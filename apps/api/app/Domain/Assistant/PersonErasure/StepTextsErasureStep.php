<?php

namespace App\Domain\Assistant\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Assistant\References\PersonTurns;
use App\Domain\People\Erasure\ErasesLateWrites;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\Person;
use App\Domain\Proposals\PersonErasure\ProposalsErasureStep;
use App\Support\Tenancy\CompanyContext;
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
final readonly class StepTextsErasureStep implements ErasesLateWrites, ErasureStep, LocksBeforeErasure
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

    public function eraseLate(ActionContext $context, array $personIds, InvocationPeriod $started): void
    {
        self::clear(array_values(array_filter($this->turns->of($personIds), $started->covers(...))));
    }

    /** @param  list<string>  $turns */
    private static function clear(array $turns): void
    {
        $cards = array_merge(...array_map(array_keys(...), array_values(PersonTurns::erasedCards())));
        self::steps($turns, $cards)->update(['result' => DB::raw("result - '".self::REASON."'")]);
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
}
