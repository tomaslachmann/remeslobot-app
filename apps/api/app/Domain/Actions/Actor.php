<?php

namespace App\Domain\Actions;

use App\Domain\Actions\Ceiling\VerdictCeiling;
use Illuminate\Support\Str;
use LogicException;

/**
 * Kdo příkaz posílá a za kterou firmu (ADR 0013, 0035).
 */
final readonly class Actor
{
    /** ID firmy vždy malými písmeny, stejně jako kontext firmy, příznak akce i `uuid::text`. */
    public ?string $companyId;

    public function __construct(
        public ActorKind $kind,
        ?string $companyId,
        public ?string $id = null,
        /** Strop verdiktu, pod kterým aktér jedná (`null` = mimo bránu, bez stropu); {@see under()}. */
        public ?VerdictCeiling $ceiling = null,
    ) {
        if (($kind === ActorKind::User) !== ($companyId === null) || ($kind === ActorKind::User && ($id === null || ! Str::isUuid($id)))) {
            throw new \InvalidArgumentException('Uživatelský aktér má vlastní UUID a žádnou firmu; ostatní aktéři musí mít firmu.');
        }
        $this->companyId = $companyId === null ? null : strtolower($companyId);
    }

    /**
     * Týž aktér pod stropem verdiktu (#344): `Actions::run` mu neprovede akci přísnější než strop
     * ani akci jiného zákazníka, než v jehož rozsahu brána rozhodla. Strop jde jen nastavit, ne
     * odebrat ani vyměnit: kdo dostal aktéra pod stropem (nástroj z `ToolRun`), z něj nevyleze.
     *
     * @throws LogicException aktér už strop má
     */
    public function under(VerdictCeiling $ceiling): self
    {
        if ($this->ceiling !== null) {
            throw new LogicException('Aktér už jedná pod stropem verdiktu; strop jde jen nastavit, ne vyměnit.');
        }

        return new self($this->kind, $this->companyId, $this->id, $ceiling);
    }

    /**
     * Jedná parťák pod stropem brány, která mu oblast povolila ({@see VerdictCeiling::grantsArea()})?
     * Pevné hranice a modul strany ho pak pustí za stranu řemeslníka.
     */
    public function actsWithGrant(): bool
    {
        return $this->kind === ActorKind::Assistant && $this->ceiling?->grantsArea() === true;
    }

    public static function user(string $userId): self
    {
        return new self(ActorKind::User, null, strtolower($userId));
    }

    public function ownerKey(): string
    {
        return $this->companyId ?? 'user:'.strtolower($this->id ?? throw new LogicException('Uživatelská akce potřebuje ID uživatele.'));
    }

    /**
     * Řemeslník sám: požadavek přihlášeného uživatele z aplikace. Událost, kterou způsobí, je jeho úkon v aplikaci
     * (`domain_events.direct`, #2196). Modul příkazu karty ho vrací také, strop mu nastaví exekutor. Kdo ho skládá
     * bez požadavku uživatele, bere {@see onBehalfOfTradesman()}.
     */
    public static function tradesman(string $companyId, string $userId): self
    {
        return new self(ActorKind::Tradesman, $companyId, $userId);
    }

    /**
     * Kód jedná za řemeslníka, který tu akci sám v aplikaci neudělal (registrace, ukázková data, konzument, #2201).
     * Smí totéž co {@see tradesman()}, ale rozhodl kód, proto má výslovný strop ({@see VerdictCeiling::explicit()})
     * jako schválený příkaz karty a v logu to jeho úkon v aplikaci není.
     */
    public static function onBehalfOfTradesman(string $companyId, string $userId): self
    {
        return self::tradesman($companyId, $userId)->under(VerdictCeiling::explicit());
    }

    public static function customerLink(string $companyId, string $personId): self
    {
        return new self(ActorKind::CustomerLink, $companyId, $personId);
    }

    /**
     * Parťák sám za sebe: v rozhovoru se zákazníkem, v odložených příkazech a konzumentech.
     * Obsah, nad kterým jedná, může pocházet od zákazníka (injekce v textu), proto stojí na
     * straně zákazníka ({@see actsForCustomer()}).
     *
     * Tenhle aktér má i myslící tah (Hlídač, ADR 0044): jeho podnět i složka můžou nést text od
     * zákazníka. Vlastního aktéra myšlení nemá; za člena firmy jedná jen volání, které ověřeně
     * navazuje na odpověď toho člena na kartu Hlídače ({@see assistantFor()}, #1927, `CallActor`
     * v modulu Assistant).
     */
    public static function assistant(string $companyId): self
    {
        return new self(ActorKind::Assistant, $companyId);
    }

    /**
     * Parťák jedná za uživatele firmy (rozhovor s parťákem, #219): `id` je uživatel, za kterého
     * jedná; `Actions::run` u každé akce ověří, že je aktivním členem firmy (`not_a_member`).
     * Smí, co smí uživatel; pevné hranice parťáka ho neodmítnou, jestli se nejdřív zeptá,
     * rozhoduje třída rizika.
     */
    public static function assistantFor(string $companyId, string $userId): self
    {
        return new self(ActorKind::Assistant, $companyId, strtolower($userId));
    }

    /**
     * Jedná aktér za uživatele firmy: řemeslník sám, nebo parťák za něj ({@see assistantFor()})?
     * Jediné místo, kde se to rozlišuje.
     */
    public function actsForUser(): bool
    {
        return $this->kind === ActorKind::Tradesman || $this->assistsUser();
    }

    /** Je aktér parťák, který jedná za uživatele ({@see assistantFor()})? */
    public function assistsUser(): bool
    {
        return $this->kind === ActorKind::Assistant && $this->id !== null;
    }

    /**
     * Stojí aktér na straně zákazníka: zákazník přes odkaz, nebo parťák, který nejedná za
     * uživatele (jeho podnět může nést text od zákazníka)?
     */
    public function actsForCustomer(): bool
    {
        return $this->kind === ActorKind::CustomerLink || ($this->kind === ActorKind::Assistant && $this->id === null);
    }

    public static function system(string $companyId): self
    {
        return new self(ActorKind::System, $companyId);
    }
}
