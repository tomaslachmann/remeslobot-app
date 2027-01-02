<?php

namespace App\Domain\Assistant\Tools\CommandCards;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Rejection;
use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Assistant\Tools\CardInResult\CardInResult;
use App\Domain\Assistant\Tools\Deferral;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\Types\Approval\PendingApprovals;
use App\Support\Json\CanonicalJson;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

/**
 * Společná kostra nástrojů `propose_*`, které samy zakládají kartu schválení s odloženým příkazem (`RaiseProposal`):
 * sloučení lidí, fakturační údaje. Obnovený tah návrh znovu neskládá (karta založená klíčem volání čeká, i když ji
 * řemeslník mezitím vyřídil), kartu skládá nástroj ve firmě tahu a co se stalo, řekne modelu jednou větou.
 * S `$replacing` nečekají na řemeslníka nikdy dvě karty téhož příkazu pro totéž: stejná karta nevznikne podruhé
 * a jiná starou nahradí. Nástroj s jiným pravidlem (sloučení: dvojice v obou směrech) hledá sám přes {@see pending()}.
 */
final readonly class CommandCards
{
    /** TODO(#746): změna textu pro model bez evalu. */
    public const string REPLACED = 'Starší kartu pro totéž nahradila tahle, withdraw_proposal už nevolej.';

    /** TODO(#746): změna textu pro model bez evalu. */
    public const string DECIDED_MEANWHILE = 'Starší kartu pro totéž řemeslník mezitím vyřídil, nová nevznikla. Ověř si, co teď platí, a navrhni znovu.';

    public function __construct(private Actions $actions, private Proposals $proposals) {}

    /**
     * Karta z `$card`, nebo výsledek pro model, proč nevznikla. S `$replacing` (pole vstupu, která určují „totéž“)
     * kostra najde čekající karty téhož příkazu na subjektu karty se stejnými hodnotami těch polí: když některá má
     * celý vstup stejný, nová nevznikne; jinak se před založením nové stáhnou, každá pod klíčem odvozeným z klíče
     * volání. Když stažení neprojde (řemeslník ji mezitím vyřídil), nová karta nevznikne: zapsalo by se to, co
     * opravoval, a nová by skončila konfliktem. Skládá se ve firmě tahu, příkazy běží až mimo její transakci.
     * S `$cardInResult` nese výsledek i text karty ({@see CardInResult}, #1685): nové, obnovené, nebo stejné čekající.
     *
     * @param  Closure(): (Deferral|ToolOutcome)  $card
     * @param  string  $failed  začátek věty pro model, když návrh založit nešlo
     * @param  list<string>|(Closure(Deferral): Collection<int, Proposal>)|null  $replacing  pole vstupu příkazu, podle kterých nová karta nahradí čekající, nebo co je z nich vybere
     */
    public function raise(ToolCall $call, ToolRun $run, Closure $card, string $failed, array|Closure|null $replacing = null, bool $cardInResult = false): ToolOutcome
    {
        $company = $run->turn->companyId;
        $raised = $this->raised($run, $failed);
        if ($raised !== null) {
            return $cardInResult ? CardInResult::raised($raised, $company) : $raised;
        }
        $prepared = CompanyContext::run($company, fn (): array|Proposal|ToolOutcome => self::prepare($card(), $replacing));
        if ($prepared instanceof Proposal) {
            $same = (new ToolOutcome(ProposeDecision::PENDING))->waitingCard($prepared->id);

            return $cardInResult ? CardInResult::waiting($same, $prepared) : $same;
        }
        if ($prepared instanceof ToolOutcome) {
            return $prepared;
        }
        [$deferral, $replaced] = $prepared;
        foreach ($replaced as $old) {
            if (! $this->proposals->withdraw($run->actor(), $old->id, "{$run->idempotencyKey}:replaces:{$old->id}")->ok()) {
                return ToolOutcome::error(self::DECIDED_MEANWHILE);
            }
        }
        $pending = $replaced->isEmpty() ? ProposeDecision::PENDING : ProposeDecision::PENDING.' '.self::REPLACED;

        $outcome = ProposeDecision::raised($this->proposals->raise($run->actor(), $run->approval($call, $deferral)), $failed, $pending);

        return $cardInResult ? CardInResult::raised($outcome, $company) : $outcome;
    }

    /**
     * {@see self::raise()} pro nastavení, které se může vrátit na dnešní stav: `$card` dostane subjekt tahu a čekající kartu
     * příkazu `$command` (nebo `null`) a vrátí kartu, nebo `Rejection`. Rejection `unchanged` při čekající kartě
     * tu kartu stáhne (jinak by šla omylem schválit) a modelu řekne `$withdrawn`; jiné odmítnutí je chyba `$notProposed`
     * a jeho důvod. Společné kostře nástrojů `propose_*` pro oslovení, obor a region a výchozí místo.
     *
     * @param  Closure(SubjectRef, Proposal|null): (Deferral|Rejection)  $card  odmítnutí vrací, nevyhazuje (PHPStan by ho z closure nepřičetl)
     * @param  list<string>|null  $replacing
     * @param  array<string, list<string>>  $waitingWith  čekající karta je jen ta s těmito hodnotami vstupu (příkaz s víc cíli, třeba šablona)
     */
    public function raiseUnlessUnchanged(ToolCall $call, ToolRun $run, string $command, Closure $card, string $failed, string $notProposed, string $withdrawn, ?array $replacing = [], array $waitingWith = []): ToolOutcome
    {
        $withdraw = null;
        $outcome = $this->raise($call, $run, function () use ($run, $command, $card, $notProposed, $withdrawn, $waitingWith, &$withdraw): Deferral|ToolOutcome {
            $subject = app(TurnSubjects::class)->proposalSubjectOf($run->turn);
            $waiting = self::pending($subject, $command, $waitingWith)->last();
            $deferral = $card($subject, $waiting);
            if ($deferral instanceof Rejection) {
                if ($deferral->reasonCode === 'unchanged' && $waiting !== null) {
                    $withdraw = $waiting->id;

                    return ToolOutcome::error($withdrawn);
                }

                return ToolOutcome::error($notProposed.$deferral->getMessage());
            }

            return $deferral;
        }, $failed, $replacing, cardInResult: true);

        return $this->withdrawn($run, $withdraw, $withdrawn) ?? $outcome;
    }

    /**
     * Stažení čekající karty `$cardId`, když nový návrh vrátil údaje na stav, který už platí: stará karta by šla omylem
     * schválit. `null`, není-li co stahovat; jinak výsledek pro model, `$said`, nebo že kartu řemeslník mezitím vyřídil.
     */
    public function withdrawn(ToolRun $run, ?string $cardId, string $said): ?ToolOutcome
    {
        if ($cardId === null) {
            return null;
        }

        return $this->proposals->withdraw($run->actor(), $cardId, "{$run->idempotencyKey}:withdraws:{$cardId}")->ok() ? new ToolOutcome($said) : ToolOutcome::error(self::DECIDED_MEANWHILE);
    }

    /**
     * Karta, kterou volání `$run` už založilo (obnovený tah), nebo `null`. Nástroj, který před kartou ověřuje vstup
     * proti datům, se zeptá napřed: karta mezitím vyřízená by vstup už nepustila (review #1441 L5).
     */
    public function raised(ToolRun $run, string $failed): ?ToolOutcome
    {
        $raised = $this->actions->completed($run->actor(), RaiseProposal::class, $run->idempotencyKey);

        return $raised === null ? null : ProposeDecision::raised($raised, $failed);
    }

    /**
     * Čekající karty příkazu `$command` na subjektu tahu, jejichž vstup má v každém poli `$inputIn` jednu z hodnot.
     * Jen na subjektu tahu: kartu v rozhovoru jiného člena řemeslník nevidí; s `$shared` i karty, které vidí celá firma. Volá se ve firmě tahu.
     *
     * @param  array<string, list<string>>  $inputIn
     * @return Collection<int, Proposal>
     */
    public static function pending(SubjectRef $subject, string $command, array $inputIn, bool $shared = false): Collection
    {
        return PendingApprovals::ofCommand($subject, $command, $inputIn, $shared);
    }

    /**
     * Poslední karta příkazu `$command` na subjektu tahu, když skončila staženou ne dřív než `$since` (okno paměti
     * nástrojů tahu: starší stažený návrh Bára z paměti nevyčte); jinak `null`. Volá se ve firmě tahu.
     */
    public static function lastWithdrawn(SubjectRef $subject, string $command, CarbonImmutable $since): ?Proposal
    {
        $last = Proposal::query()->where('subject_type', $subject->type)->where('subject_id', $subject->id)
            ->where('type', ApprovalType::NAME)->where('payload->command->type', $command)
            ->orderByDesc('created_at')->first();

        return $last?->status === ProposalStatus::Withdrawn && $last->withdrawn_at !== null && $last->withdrawn_at >= $since ? $last : null;
    }

    /**
     * Karta a čekající karty, které nahradí; stejná karta, která už čeká; nebo proč karta nevznikla.
     *
     * @param  list<string>|(Closure(Deferral): Collection<int, Proposal>)|null  $replacing
     * @return array{0: Deferral, 1: Collection<int, Proposal>}|Proposal|ToolOutcome
     */
    private static function prepare(Deferral|ToolOutcome $card, array|Closure|null $replacing): array|Proposal|ToolOutcome
    {
        if ($card instanceof ToolOutcome || $replacing === null) {
            return $card instanceof ToolOutcome ? $card : [$card, new Collection];
        }
        $input = $card->command->input;
        $waiting = $replacing instanceof Closure ? $replacing($card) : self::waiting($card, $replacing);

        return $waiting->first(fn (Proposal $old): bool => self::sameInput($input, data_get($old->payload, 'command.input'))) ?? [$card, $waiting];
    }

    /**
     * @param  list<string>  $fields
     * @return Collection<int, Proposal>
     */
    private static function waiting(Deferral $card, array $fields): Collection
    {
        return self::pending($card->subject, $card->command->name, array_combine($fields, array_map(fn (string $field): array => [Arr::string($card->command->input, $field)], $fields)));
    }

    /**
     * Týž vstup karty bez ohledu na pořadí klíčů na všech úrovních (JSONB je ukládá po svém, i ve vnořených objektech
     * jako náhled karty faktury), {@see CanonicalJson}.
     *
     * @param  array<string, mixed>  $input
     */
    private static function sameInput(array $input, mixed $stored): bool
    {
        return is_array($stored) && CanonicalJson::encode($input) === CanonicalJson::encode($stored);
    }
}
