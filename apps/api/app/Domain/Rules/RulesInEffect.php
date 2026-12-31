<?php

namespace App\Domain\Rules;

use App\Domain\Actions\Rejection;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Authorization\Precision;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\MessageAreas;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Memo\ScopedMemo;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use UnexpectedValueException;

/**
 * Která dohoda daného druhu pro cíl platí (ADR 0044, #259): ze všech platných verzí aktivních
 * dohod, do jejichž rozsahu cíl patří, vyhraje ta nejkonkrétnější (pořadí dává registr typů rozsahu). Na stejné úrovni rozsahu vyhraje novější verze (vynucené druhy tam mají nejvýš
 * jednu, `EXCLUDE`). Volné věty platí všechny najednou ({@see all()}, #261). Bez dohody platí
 * výchozí věta druhu, má-li ji. Čte ve firmě z kontextu (RLS).
 *
 * @phpstan-type VersionRow object{id: string, rule_id: string, kind: string, params: string, scope_type: string, scope_id: string, canonical_sentence: string, origin: string, origin_ref: ?string, valid_from: string, signed: bool, settles: string}
 */
final readonly class RulesInEffect
{
    /** @param  list<array{row: VersionRow, supersedes: ?string}>  $assumed  dohody, které ještě zapsané nejsou ({@see self::assuming()}) */
    public function __construct(
        private RuleKinds $kinds,
        private ScopeTypes $scopes,
        private MessageAreas $areas,
        private array $assumed = [],
    ) {}

    /**
     * Tytéž dohody, jako by řemeslník právě najednou potvrdil i `$rules` ({@see self::assumed()}), bez těch, které by zápis
     * nahradil nebo ukončil. Dohodu, která chce podpis, by podepsal, jinak nevznikne. Nic se nezapíše; ptá se ten, kdo
     * dohodu teprve nabízí, ať neslíbí, co by nesplnila. Ve firmě z kontextu volajícího.
     *
     * @throws Rejection dohodu by nešlo zapsat
     */
    public function assuming(AgreeRule ...$rules): self
    {
        $now = CarbonImmutable::now('UTC')->format('Y-m-d\TH:i:s.u');

        return new self($this->kinds, $this->scopes, $this->areas, [...$this->assumed, ...array_map(function (AgreeRule $rule) use ($now): array {
            $draft = RuleDraft::from($rule, CompanyContext::active());

            return ['supersedes' => $rule->supersedes === null ? null : strtolower($rule->supersedes), 'row' => (object) [
                'id' => $draft->versionId ?? (string) Str::uuid7(),
                'rule_id' => (string) Str::uuid7(),
                'kind' => $draft->kind->name(),
                'params' => json_encode((object) $draft->params, JSON_THROW_ON_ERROR),
                'scope_type' => $draft->scopeType,
                'scope_id' => $draft->scopeId,
                'canonical_sentence' => $draft->sentence,
                'origin' => $draft->origin->value,
                'origin_ref' => $draft->originRef,
                'valid_from' => $now,
                'signed' => RuleDraft::needsSignature($draft->kind, $draft->params),
                'settles' => json_encode($draft->settles, JSON_THROW_ON_ERROR),
            ]];
        }, array_values($rules))]);
    }

    /**
     * Dohody, se kterými se počítá navíc ({@see self::assuming()}).
     *
     * @return list<RuleInEffect>
     */
    public function assumed(): array
    {
        return array_map(fn (array $assumed): RuleInEffect => $this->agreement($assumed['row']), $this->assumed);
    }

    /**
     * Jedna dohoda druhu pro cíl: nejkonkrétnější, na stejné úrovni novější; bez dohody výchozí
     * věta druhu, nebo `null`. U druhu, jehož dohody platí najednou, je to jen ta první z {@see all()}.
     */
    public function of(string $kind, RuleTarget $target, ?CarbonInterface $at = null): ?RuleInEffect
    {
        $module = $this->kinds->get($kind);

        return $this->covering($module, $target, $at)[0] ?? $this->fallback($module);
    }

    /**
     * Všechny dohody druhu, které pro cíl platí: u druhu, jehož dohody platí najednou (volné věty,
     * {@see RuleKind::stacks()}), každá, která cíl pokrývá, od nejkonkrétnější a na stejné úrovni od
     * novější; u ostatních jen ta z {@see of()}. Bez dohody výchozí věta druhu, má-li ji.
     *
     * @return list<RuleInEffect>
     */
    public function all(string $kind, RuleTarget $target, ?CarbonInterface $at = null): array
    {
        $module = $this->kinds->get($kind);
        $covering = $this->covering($module, $target, $at);
        if (! $module->stacks()) {
            $covering = array_slice($covering, 0, 1);
        }
        $fallback = $this->fallback($module);

        return $covering !== [] || $fallback === null ? $covering : [$fallback];
    }

    /**
     * Každá platná dohoda druhu, jejíž rozsah cíl pokrývá, od nejkonkrétnější a na stejné úrovni od novější, i u druhu,
     * kde jinak platí jen jedna ({@see of()}); bez výchozí věty. Pro druh, jehož dohoda mluví jen o části věci (oblast
     * „nikdy nezahajuj“, #260): ten si z vrstev sám vybere první, která se na věc vztahuje.
     *
     * @return list<RuleInEffect>
     */
    public function layered(string $kind, RuleTarget $target, ?CarbonInterface $at = null): array
    {
        return $this->covering($this->kinds->get($kind), $target, $at);
    }

    /**
     * Platné dohody druhu přesně na rozsahu (typ a uložené `scope_id`), od novější: co nová dohoda
     * na stejné úrovni může nahradit (`supersedes`, `propose_rule`, #261).
     *
     * @return list<RuleInEffect>
     */
    public function onScope(string $kind, string $scopeType, string $scopeId, ?CarbonInterface $at = null): array
    {
        $rows = array_filter(
            $this->candidates($this->kinds->get($kind)->name(), $at),
            fn (object $row) => $row->scope_type === $scopeType && $row->scope_id === $scopeId,
        );

        return $this->newestFirst($rows);
    }

    /**
     * Kdy se naposled změnila dohoda druhu v oblasti `$topic` (dohoda bez oblasti mluví o všech) na každém rozsahu,
     * kde kdy nějaká byla: začátek nebo konec platnosti kterékoli verze, i ukončené dohody. Co se stalo před změnou,
     * o nové dohodě nic neříká (#264: schválení před zrušením dohody ji znovu nedoloží, ani pro užší rozsah).
     *
     * @return list<array{scope_type: string, scope_id: string, at: CarbonImmutable}>
     */
    public function lastChanges(string $kind, string $topic): array
    {
        /** @var list<object{scope_type: string, scope_id: string, at: string}> $rows */
        $rows = DB::select(<<<'SQL'
            select scope_type, scope_id,
                   to_char(max(case when upper_inf(valid_during) then lower(valid_during) else upper(valid_during) end) at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US') as at
            from rule_versions
            where kind = ? and rule_version_topic(params) in ('', ?)
            group by scope_type, scope_id
            SQL, [$this->kinds->get($kind)->name(), $topic]);

        return array_map(fn (object $row) => ['scope_type' => $row->scope_type, 'scope_id' => $row->scope_id,
            'at' => CarbonImmutable::createFromFormat('Y-m-d\\TH:i:s.u', $row->at, 'UTC') ?? throw new UnexpectedValueException("Změna dohody {$row->at} nemá tvar.")], $rows);
    }

    /**
     * Všechny platné dohody firmy, každého druhu a rozsahu, od novější: co firma s Bárou teď má dohodnuté
     * (oddíl Dohody v Šuplíku, `RuleBook`).
     *
     * @return list<RuleInEffect>
     */
    public function everything(?CarbonInterface $at = null): array
    {
        return $this->newestFirst($this->candidates(null, $at));
    }

    /**
     * ID platných dohod, u jejichž střetu s dohodou `$rule` řemeslník řekl „jednej sama“ ({@see RuleInEffect::settledWith()}).
     *
     * @return list<string>
     */
    public function settledWith(RuleInEffect $rule): array
    {
        return array_values(array_map(fn (RuleInEffect $other): string => (string) $other->versionId, array_filter($this->everything(), $rule->settledWith(...))));
    }

    /**
     * Všechny platné dohody firmy od nejkonkrétnějšího rozsahu, na stejné úrovni od novější: jedno čtení pro rozhodnutí
     * o úkonu, ze kterého si každý druh vybere dohody svého cíle bez dalšího dotazu.
     *
     * @return list<RuleInEffect>
     */
    public function ranked(): array
    {
        return $this->mostSpecificFirst($this->candidates(null, null));
    }

    /**
     * Platné dohody, které by zápis předpokládaných ({@see self::assuming()}) nahradil nebo ukončil, od novější.
     *
     * @return list<RuleInEffect>
     */
    public function displaced(): array
    {
        return $this->newestFirst(array_filter($this->standing(null), $this->isDisplaced(...)));
    }

    /**
     * Přidá předpokládané dohody druhu `$kind` (bez něj všech) a vynechá platné, které by jejich zápis nahradil nebo ukončil.
     * Předpokládané se mezi sebou nenahrazují ani neukončují: řemeslník řekl všechny.
     *
     * @param  list<VersionRow>  $rows
     * @return list<VersionRow>
     */
    private function withAssumed(array $rows, ?string $kind): array
    {
        $assumed = array_filter(array_column($this->assumed, 'row'), fn (object $row): bool => $kind === null || $row->kind === $kind);

        return [...array_values(array_filter($rows, fn (object $row): bool => ! $this->isDisplaced($row))), ...array_values($assumed)];
    }

    /** @param  VersionRow  $row */
    private function isDisplaced(object $row): bool
    {
        return array_any($this->assumed, fn (array $assumed): bool => $this->displaces($assumed['row'], $assumed['supersedes'], $row));
    }

    /**
     * U druhu, jehož dohody platí najednou (volné věty), nahradí nová jen tu, kterou řemeslník nahradit řekl.
     *
     * @param  VersionRow  $new
     * @param  VersionRow  $row
     */
    private function displaces(object $new, ?string $supersedes, object $row): bool
    {
        if ($row->kind !== $new->kind || $row->scope_type !== $new->scope_type || $row->scope_id !== $new->scope_id) {
            return false;
        }
        $kind = $this->kinds->get($new->kind);

        return match (AgreementRelation::between($kind, self::paramsOf($new), self::paramsOf($row))) {
            AgreementRelation::Replaces => ! $kind->stacks() || $row->id === $supersedes,
            AgreementRelation::Contradicts => true,
            null => false,
        };
    }

    /**
     * @param  VersionRow  $row
     * @return array<string, mixed>
     */
    private static function paramsOf(object $row): array
    {
        /** @var array<string, mixed> */
        return json_decode($row->params, true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * @param  array<array-key, VersionRow>  $rows
     * @return list<RuleInEffect>
     */
    private function newestFirst(array $rows): array
    {
        usort($rows, fn (object $a, object $b): int => [$b->valid_from, $b->id] <=> [$a->valid_from, $a->id]);

        return array_map($this->agreement(...), $rows);
    }

    /**
     * Platné dohody druhu, jejichž rozsah cíl pokrývá, od nejkonkrétnější; na stejné úrovni od novější.
     *
     * @return list<RuleInEffect>
     */
    private function covering(RuleKind $module, RuleTarget $target, ?CarbonInterface $at): array
    {
        $covering = [];

        foreach ($this->candidates($module->name(), $at) as $row) {
            if ($target->covers($row->scope_type, $row->scope_id)) {
                $covering[] = $row;
            }
        }

        return $this->mostSpecificFirst($covering);
    }

    /**
     * Dohody zapsané ve stejný okamžik řekl řemeslník najednou: napřed ta s užší oblastí, stejně jako mezi nimi rozhoduje
     * {@see Precision}, ať je zapsal v kterémkoli pořadí.
     *
     * @param  list<VersionRow>  $rows
     * @return list<RuleInEffect>
     */
    private function mostSpecificFirst(array $rows): array
    {
        $ranked = array_map(fn (object $row): array => ['rank' => [$this->scopes->get($row->scope_type)->specificity(), $row->valid_from, $this->narrowness($row), $row->id], 'rule' => $this->agreement($row)], $rows);
        usort($ranked, fn (array $a, array $b): int => $b['rank'] <=> $a['rank']);

        return array_column($ranked, 'rule');
    }

    /** @param  VersionRow  $row */
    private function narrowness(object $row): int
    {
        $area = AreaAgreements::topicOf(self::paramsOf($row));

        return $area === null ? 0 : count($this->areas->covering($area));
    }

    /** @param  VersionRow  $row */
    private function agreement(object $row): RuleInEffect
    {
        $validFrom = CarbonImmutable::createFromFormat('Y-m-d\\TH:i:s.u', $row->valid_from, 'UTC')
            ?? throw new UnexpectedValueException("Začátek platnosti {$row->valid_from} nemá tvar.");

        /** @var list<string> $settles */
        $settles = json_decode($row->settles, true, flags: JSON_THROW_ON_ERROR);

        return RuleInEffect::agreement($row->kind, $row->canonical_sentence, self::paramsOf($row), $row->id, $row->scope_type, $row->scope_id, $validFrom, $row->rule_id, RuleOrigin::from($row->origin), $row->origin_ref, $row->signed, $settles);
    }

    private function fallback(RuleKind $module): ?RuleInEffect
    {
        $fallback = $module->fallback();

        return $fallback === null ? null : RuleInEffect::fallback($module->name(), $fallback);
    }

    /**
     * Jediné místo, které říká, co „platí“: verze platné v okamžiku `$at` (bez něj teď) u aktivních dohod,
     * jen druhu `$kind`, nebo všech druhů; `valid_from` v UTC s mikrosekundami, takže se dá porovnat jako text. Dohody
     * platné teď se ve výpisu karet čtou jednou pro všechny karty ({@see ScopedMemo}) a patří k nim i předpokládané
     * ({@see self::assuming()}).
     *
     * @return list<VersionRow>
     */
    private function candidates(?string $kind, ?CarbonInterface $at): array
    {
        return $at !== null ? $this->read($kind, $at) : $this->withAssumed($this->standing($kind), $kind);
    }

    /**
     * Zapsané dohody platné teď, bez předpokládaných.
     *
     * @return list<VersionRow>
     */
    private function standing(?string $kind): array
    {
        return ScopedMemo::remember(self::class.':'.CompanyContext::current().":{$kind}", fn (): array => $this->read($kind, CarbonImmutable::now()));
    }

    /** @return list<VersionRow> */
    private function read(?string $kind, CarbonInterface $at): array
    {
        $bindings = [RuleState::Active->value, $at->toIso8601ZuluString('microsecond')];
        $kindFilter = $kind === null ? '' : 'and v.kind = ?';
        if ($kind !== null) {
            $bindings[] = $kind;
        }

        /** @var list<VersionRow> */
        return DB::select(<<<SQL
            select v.id, v.rule_id, v.kind, v.params, v.scope_type, v.scope_id, v.canonical_sentence, v.origin, v.origin_ref,
                   v.signed_key_fingerprint is not null as signed, v.settles,
                   to_char(lower(v.valid_during) at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US') as valid_from
            from rule_versions v
            join rules r on r.company_id = v.company_id and r.id = v.rule_id
            where r.state = ? and v.valid_during @> ?::timestamptz {$kindFilter}
            SQL, $bindings);
    }
}
