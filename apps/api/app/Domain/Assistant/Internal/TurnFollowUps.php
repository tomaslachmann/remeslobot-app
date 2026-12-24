<?php

namespace App\Domain\Assistant\Internal;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\FollowUp\CustomerFollowUp;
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
        if ($turn->trigger !== self::TRIGGER) {
            return null;
        }
        $proposalId = CompanyContext::run($turn->companyId, fn () => TurnStepRecord::query()->where(['turn_id' => $turn->id, 'kind' => TurnStepKind::Proposal])->orderBy('seq')->value('proposal_id'));

        return is_string($proposalId) ? $proposalId : null;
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
     * ID skončených navazujících tahů k návrhu (obvykle jeden): podle nich se pozná karta, kterou navazující tah založil.
     *
     * @return list<string>
     */
    public function endedIds(string $companyId, string $proposalId): array
    {
        /** @var list<string> */
        return CompanyContext::run($companyId, fn () => TurnStepRecord::query()
            ->where(['kind' => TurnStepKind::Proposal, 'proposal_id' => $proposalId])
            ->whereIn('turn_id', TurnRecord::query()->where('trigger', self::TRIGGER)->where('state', '!=', TurnState::Running)->select('id'))
            ->orderBy('turn_id')->pluck('turn_id')->unique()->values()->all());
    }

    /**
     * Je mezi tahy `$turns` navazující tah k návrhu?
     *
     * @param  Builder<TurnRecord>  $turns
     */
    private function followUpAmong(string $companyId, string $proposalId, Builder $turns): bool
    {
        return CompanyContext::run($companyId, fn () => TurnStepRecord::query()
            ->where(['kind' => TurnStepKind::Proposal, 'proposal_id' => $proposalId])
            ->whereIn('turn_id', $turns->where('trigger', self::TRIGGER)->select('id'))
            ->exists());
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
