<?php

namespace App\Domain\Actions\Ceiling;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\RiskDecision;
use App\Domain\Actions\Risk\Verdict;
use Closure;

/**
 * Strop verdiktu (#344): nejpřísnější rozhodnutí třídy rizika, které se pod ním ještě provede,
 * zákazník, v jehož rozsahu brána rozhodla, a jestli brána pustila akci, protože řemeslník
 * oblast povolil. Nese ho aktér ({@see Actor::under()}) a vynucuje `Actions::run`: akci přísnější
 * než strop odmítne `above_ceiling`, akci jiného zákazníka než rozsahu `outside_ceiling_scope`
 * (zákazník B textem „týká se pana Nováka“ nedostane povolení zákazníka A). Aktér bez stropu
 * (řemeslník, systém, parťák mimo nástroj) se chová jako dřív; nástroj bez stropu neběží nikdy.
 *
 * Odkaz do portálu strop zúží i na svou zakázku ({@see onJob()}, ADR 0047, #35); odkaz na člověka bez zakázky
 * nepustí žádnou akci zakázky ({@see withoutJob()}, #1881).
 *
 * Strop nastaví brána nástrojů z rozhodnutí o volání ({@see gate()}), bez rozhodnutí platí
 * nejpřísnější ({@see freeOnly()}); schválený odložený příkaz a šablona režimu mají výslovný
 * strop ({@see explicit()}).
 */
final readonly class VerdictCeiling
{
    public const string ABOVE_CEILING = 'above_ceiling';

    public const string OUTSIDE_SCOPE = 'outside_ceiling_scope';

    private function __construct(
        /** Nejpřísnější rozhodnutí třídy rizika, které se pod stropem provede. */
        public Verdict $limit,
        /** Zákazník rozsahu (`null` = volání bez zákazníka); u stropu bez rozsahu nic neznamená. */
        public ?string $personId,
        /** Ověřuje strop zákazníka akce? */
        public bool $scoped,
        /** Pustila brána akce, protože řemeslník parťákovi oblast povolil ({@see grantsArea()})? */
        public bool $granted,
        /** Zakázka rozsahu (`null` = strop zakázku nehlídá), {@see onJob()}. */
        public ?string $jobId = null,
        /** Nepustí žádnou akci zakázky ({@see withoutJob()})? */
        public bool $jobless = false,
    ) {}

    /**
     * Strop z rozhodnutí brány o volání nástroje v rozsahu zákazníka `$personId`, kterého se volání
     * týká (z režimu tahu, nikdy z argumentu modelu). Proveď a proveď a oznam pustí akce do svého
     * verdiktu; navrhni a odmítni jen volné akce (třeba založení návrhu), nic, co by mělo čekat na
     * řemeslníka. `$granted` je výslovný příznak rozhodnutí brány ({@see RiskDecision::$granted}),
     * neodvozuje se z verdiktu: proveď a oznam může v tabulce brány (#345) vzniknout i jinak.
     */
    public static function gate(Verdict $verdict, ?string $personId, bool $granted): self
    {
        $executes = $verdict->executes();

        return new self($executes ? $verdict : Verdict::Execute, $personId === null ? null : strtolower($personId), true, $granted && $executes);
    }

    /**
     * Nejpřísnější strop: jen volné akce, bez zákazníka a bez povolení. Platí pro nástroj, kterému
     * brána strop nedala (allowlist režimu, odmítnutí, krok tahu uložený bez stropu): nástroj nikdy
     * neběží bez stropu (fail-closed).
     */
    public static function freeOnly(): self
    {
        return self::gate(Verdict::Reject, null, false);
    }

    /**
     * Výslovný strop mimo bránu, rozhodl člověk nebo kód: schválený odložený příkaz (řemeslník
     * souhlasil s konkrétním příkazem, provede se i to, co by jinak byl návrh), kód, který jedná za
     * řemeslníka ({@see Actor::onBehalfOfTradesman()}, #2201), šablona režimu
     * (text z kódu, ne z modelu, smí ven bez řemeslníka, návrh §1.3) a odpověď po kontrole, kterou
     * posílá režim (text ověřil `reply_customer`, zakladatel 7. 11. 2026: „Bez ceny a termínu sama
     * (Recommended)“; rozšíří se s tvrzeními o ceně a termínu, ty jdou přes bránu). Pustí akci do „navrhni“ bez
     * kontroly rozsahu a bez povolení oblasti; odmítnutí třídy rizika platí dál (`Actions::run`
     * ho vrací dřív) a hranice odchozích zpráv taky.
     */
    public static function explicit(): self
    {
        return new self(Verdict::Propose, null, false, false);
    }

    /**
     * Týž strop zúžený na zakázku `$jobId` (odkaz do portálu patří jedné zakázce, ADR 0047): akce
     * jiné zakázky, i téhož zákazníka, a akce, která zakázku nedeklaruje ({@see ConcernsJob}), se
     * pod ním neprovede ({@see jobRefusal()}).
     */
    public function onJob(string $jobId): self
    {
        return new self($this->limit, $this->personId, $this->scoped, $this->granted, strtolower($jobId));
    }

    /**
     * Týž strop bez zakázky (odkaz do portálu na člověka, #1881, ADR 0047): akce, která deklaruje zakázku
     * ({@see ConcernsJob}), se pod ním neprovede, ani u zakázky téhož zákazníka (fail-closed).
     */
    public function withoutJob(): self
    {
        return new self($this->limit, $this->personId, $this->scoped, $this->granted, null, true);
    }

    /**
     * Odmítnutí akce mimo zakázku stropu, nebo `null` (strop zakázku nehlídá, akce jeho zakázky, nebo pod stropem
     * bez zakázky akce bez zakázky). `$jobId` vrátí zakázku akce ({@see ConcernsJob}), `null` = akce zakázku
     * nedeklaruje; volá se jen u stropu se zakázkou nebo bez zakázky, jinde by byl dotaz navíc.
     *
     * @param  Closure(): ?string  $jobId
     */
    public function jobRefusal(Closure $jobId): ?Rejection
    {
        if ($this->jobless) {
            return $jobId() === null ? null : new Rejection(self::OUTSIDE_SCOPE, 'Akce se týká zakázky, ale odkaz žádnou nemá: neprovede se.');
        }
        if ($this->jobId === null) {
            return null;
        }
        $actual = $jobId();
        if ($actual === null) {
            return new Rejection(self::OUTSIDE_SCOPE, 'Akce neříká, které zakázky se týká: pod odkazem se neprovede.');
        }

        return strtolower($actual) !== $this->jobId
            ? new Rejection(self::OUTSIDE_SCOPE, 'Akce se týká jiné zakázky, než ke které patří odkaz: neprovede se.')
            : null;
    }

    /**
     * Pustila brána akci, protože řemeslník parťákovi oblast povolil? Příznak je z rozhodnutí brány
     * ({@see gate()}); `Actions::run` před pevnými hranicemi ověřil, že akce do stropu i rozsahu
     * patří, takže povolení platí pro její typ i jejího zákazníka. Podle toho pevné hranice a modul
     * strany pustí parťáka v rozhovoru se zákazníkem za stranu řemeslníka (zakladatel 3. 11. 2026:
     * „Potvrdit i držet čas na práci“).
     */
    public function grantsArea(): bool
    {
        return $this->granted;
    }

    /**
     * Odmítnutí akce zákazníka ({@see ConcernsCustomer}) mimo rozsah stropu, nebo `null`. Zákazník
     * se porovná přesně, i `null`: akce bez zákazníka (místnost bez člověka) rozsah zákazníka A
     * nepřejde, takže jí povolení pro všechny zákazníky v rozhovoru s A nepomůže (fail-closed,
     * review #348, kolo 3, S1). Akce bez zákazníka ({@see ConcernsNoCustomer}) rozsah neověřuje.
     *
     * Rozsah podle zákazníka dvě místnosti bez člověka nerozliší; nástroje proto berou místnost
     * z tahu (`subjectId`), žádný argument modelu ji neurčuje (`ToolRoomFromTurnTest`).
     *
     * @param  RiskDecision  $decision  rozhodnutí třídy rizika pro skutečný typ akce a jejího zákazníka
     * @param  string|null  $customerId  zákazník z načteného agregátu akce, `null` = agregát zákazníka nemá
     */
    public function scopeRefusal(RiskDecision $decision, ?string $customerId): ?Rejection
    {
        return $this->scoped && ($customerId === null ? null : strtolower($customerId)) !== $this->personId
            ? new Rejection(self::OUTSIDE_SCOPE, 'Akce se týká jiného zákazníka, než pro kterého brána rozhodla: neprovede se.', ['risk_class' => $decision->riskClass])
            : null;
    }

    /**
     * Odmítnutí akce přísnější než strop, nebo `null`.
     *
     * @param  RiskDecision  $decision  rozhodnutí třídy rizika pro skutečný typ akce
     */
    public function refusal(RiskDecision $decision): ?Rejection
    {
        return $decision->verdict->severity() > $this->limit->severity()
            ? new Rejection(self::ABOVE_CEILING, 'Akce je přísnější, než brána pustila: neprovede se.', [
                'risk_class' => $decision->riskClass,
                'verdict' => $decision->verdict->value,
                'ceiling' => $this->limit->value,
            ])
            : null;
    }
}
