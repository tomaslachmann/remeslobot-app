<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Vazba navazujících tahů na návrhy (CONTEXT: Navazující tah; #731; {@see CustomerFollowUp}): vazba je
 * první krok tahu a zapíše se s ním v jedné transakci, takže tah bez ní nevznikne.
 */
final readonly class TurnFollowUps
{
    /** Podnět navazujícího tahu (CHECK ho znal od začátku). */
    public const string TRIGGER = 'proposal';

    /** Pořadí kroku s vazbou: zapisuje se s tahem v jedné transakci jako jeho první krok. */
    private const int BINDING_SEQ = 1;

    public function __construct(private TurnJournal $journal) {}

    /**
     * Založí navazující tah k návrhu `$proposalId`. `$inputId` je zpráva, na kterou Bára odpovídá.
     * `null`, když na subjektu už jiný tah běží.
     */
    public function start(string $companyId, AssistantMode $mode, string $subjectType, string $subjectId, ?string $afterInputId, string $inputId, string $agentVersion, string $proposalId): ?AssistantTurn
    {
        try {
            return CompanyContext::run($companyId, function () use ($companyId, $mode, $subjectType, $subjectId, $afterInputId, $inputId, $agentVersion, $proposalId): AssistantTurn {
                $turn = TurnRecord::on(Connections::LOG)->create([
                    'company_id' => $companyId,
                    'mode' => $mode,
                    'subject_type' => $subjectType,
                    'subject_id' => $subjectId,
                    'trigger' => self::TRIGGER,
                    'after_input_id' => $afterInputId,
                    'last_input_id' => $inputId,
                    'agent_version' => $agentVersion,
                    'state' => TurnState::Running,
                ])->refresh()->turn();
                $this->journal->recordProposal($turn, $proposalId);

                return $turn;
            }, Connections::LOG);
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Rozsah vstupů tahu `$turnId`; `null` = tah neznámý, nebo vstupy ze zpráv nebere (tah z podnětů,
     * #1093). Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * @return array{after: ?string, last: string}|null
     */
    public function inputsOf(string $turnId): ?array
    {
        $turn = TurnRecord::query()->whereKey($turnId)->first(['after_input_id', 'last_input_id']);

        return $turn?->last_input_id === null ? null : ['after' => $turn->after_input_id, 'last' => $turn->last_input_id];
    }

    /** Návrh, na který tah navazuje; `null` = běžný tah, nebo vazba chybí. */
    public function of(AssistantTurn $turn): ?string
    {
        return $turn->trigger === self::TRIGGER ? $this->followedBy($turn->companyId, $turn->id) : null;
    }

    /**
     * Návrh, na který navazuje tah `$turnId`; `null` = tah není navazující, nebo vazba chybí. Podle něj se pozná, ze které
     * odpovědi řemeslníka je karta, kterou navazující tah založil.
     */
    public function followedBy(string $companyId, string $turnId): ?string
    {
        $proposalId = CompanyContext::run($companyId, fn () => $this->bindings(TurnRecord::query())->where('turn_id', $turnId)->value('proposal_id'));

        return is_string($proposalId) ? $proposalId : null;
    }

    /** Navazující tah, který předává odpověď na návrh `$proposalId`, v jakémkoli stavu; `null` = nevznikl. */
    public function relaying(string $companyId, string $proposalId): ?AssistantTurn
    {
        return CompanyContext::run($companyId, function () use ($proposalId): ?AssistantTurn {
            $turnId = $this->bindings(TurnRecord::query())->where('proposal_id', $proposalId)->value('turn_id');

            return is_string($turnId) ? TurnRecord::query()->find($turnId)?->turn() : null;
        });
    }

    /**
     * Zúží návrhy `$proposals` na ty, které mohou zákazníkovi místností `$roomIds` nést odpověď řemeslníka: založil je
     * navazující tah nad nimi, nebo vznikly provedením odpovědi (`follows_id`) na kartu z tahu nad nimi. Čte ve firmě
     * z `CompanyContext::run()` volajícího.
     *
     * @param  Builder<Proposal>  $proposals
     * @param  list<string>  $roomIds
     * @return Builder<Proposal>
     */
    public function relayedOver(Builder $proposals, array $roomIds): Builder
    {
        $turns = TurnRecord::query()->whereIn('subject_id', $roomIds)->select('id');

        return $proposals->where(fn ($from) => $from
            ->whereIn('turn_id', $turns->clone()->where('trigger', self::TRIGGER))
            ->orWhereIn('follows_id', Proposal::query()->whereIn('turn_id', $turns)->select('id')));
    }

    /** Vznikl už k návrhu navazující tah? */
    public function exists(string $companyId, string $proposalId): bool
    {
        return $this->followUpAmong($companyId, $proposalId, TurnRecord::query());
    }

    /**
     * Vznikl k návrhu navazující tah a skončil, jakkoli (odpověděl, mlčel, selhal, zrušil se)? Myšlení po předané
     * odpovědi čeká na konec navazujícího tahu (#1218, stráž `follow_up_pending`).
     */
    public function ended(string $companyId, string $proposalId): bool
    {
        return $this->followUpAmong($companyId, $proposalId, TurnRecord::query()->where('state', '!=', TurnState::Running));
    }

    /**
     * Je mezi tahy `$turns` navazující tah k návrhu?
     *
     * @param  Builder<TurnRecord>  $turns
     */
    private function followUpAmong(string $companyId, string $proposalId, Builder $turns): bool
    {
        return CompanyContext::run($companyId, fn () => $this->bindings($turns)->where('proposal_id', $proposalId)->exists());
    }

    /**
     * Vazby navazujících tahů mezi `$turns` na návrh, na který navazují: jen první krok tahu ({@see self::start()}).
     * Další kroky `proposal` téhož tahu jsou návrhy, které tah sám založil (záložní předání po selhání), a k těm
     * navazující tah teprve vzniknout může: jinak by řemeslníkovo „pošli mu to“ na takové předání nikdo nepředal
     * (živé přehrání PR #2361). Čte ve firmě z `CompanyContext::run()` volajícího.
     *
     * TODO(#2380): když zpráva s jeho odpovědí kontrolou oprávněně neprojde, nemá po vyčerpaných pokusech vzniknout nové
     * předání k věci, kterou už rozhodl, ale zpráva má jít k němu na kartu s nálezem (zakladatel 24. 12. 2026: „Zpráva jde
     * ke mně na kartu (Doporučeno)“). Nezávislé opakování kontroly nálezu je #2381.
     *
     * @param  Builder<TurnRecord>  $turns
     * @return Builder<TurnStepRecord>
     */
    private function bindings(Builder $turns): Builder
    {
        return TurnStepRecord::query()->where(['kind' => TurnStepKind::Proposal, 'seq' => self::BINDING_SEQ])
            ->whereIn('turn_id', $turns->where('trigger', self::TRIGGER)->select('id'));
    }

    /**
     * Navazující tahy režimu `$mode`, které odpovídaly na některý ze vstupů, v kterékoli místnosti
     * (po přesměrování běžel tah v cílové).
     *
     * @param  list<string>  $inputIds
     * @return list<AssistantTurn>
     */
    public function answering(string $companyId, AssistantMode $mode, array $inputIds): array
    {
        return CompanyContext::run($companyId, fn () => array_values(TurnRecord::query()
            ->where(['mode' => $mode, 'trigger' => self::TRIGGER])->whereIn('last_input_id', $inputIds)
            ->orderBy('id')->get()->map(fn (TurnRecord $record) => $record->turn())->all()));
    }

    /**
     * Navazující tahy režimu `$mode` nad místnostmi `$subjectIds`, které skončily (jakkoli) v `$since` nebo později.
     *
     * @param  list<string>  $subjectIds
     * @return list<AssistantTurn>
     */
    public function endedSince(string $companyId, AssistantMode $mode, array $subjectIds, CarbonInterface $since): array
    {
        return CompanyContext::run($companyId, fn () => array_values(TurnRecord::query()
            ->where(['mode' => $mode, 'trigger' => self::TRIGGER])->whereIn('subject_id', $subjectIds)
            ->where('state', '!=', TurnState::Running)->where('updated_at', '>=', $since->toImmutable()->utc()->format('Y-m-d H:i:s.uP'))
            ->orderBy('id')->get()->map(fn (TurnRecord $record) => $record->turn())->all()));
    }
}
