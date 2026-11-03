<?php

namespace App\Domain\Actions;

use Illuminate\Support\Str;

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
    ) {
        if (($kind === ActorKind::User) !== ($companyId === null) || ($kind === ActorKind::User && ($id === null || ! Str::isUuid($id)))) {
            throw new \InvalidArgumentException('Uživatelský aktér má vlastní UUID a žádnou firmu; ostatní aktéři musí mít firmu.');
        }
        $this->companyId = $companyId === null ? null : strtolower($companyId);
    }

    public static function user(string $userId): self
    {
        return new self(ActorKind::User, null, strtolower($userId));
    }

    public function ownerKey(): string
    {
        return $this->companyId ?? 'user:'.strtolower($this->id ?? throw new \LogicException('Uživatelská akce potřebuje ID uživatele.'));
    }

    public static function tradesman(string $companyId, string $userId): self
    {
        return new self(ActorKind::Tradesman, $companyId, $userId);
    }

    public static function customerLink(string $companyId, string $personId): self
    {
        return new self(ActorKind::CustomerLink, $companyId, $personId);
    }

    /**
     * Parťák sám za sebe: v rozhovoru se zákazníkem a v Hlídači. Obsah, nad kterým jedná, může
     * pocházet od zákazníka (injekce v textu), proto stojí na straně zákazníka
     * ({@see actsForCustomer()}).
     */
    public static function assistant(string $companyId): self
    {
        return new self(ActorKind::Assistant, $companyId);
    }

    /**
     * Parťák jedná za uživatele firmy (rozhovor s parťákem, #219): `id` je uživatel, za kterého
     * jedná. Je to pořád parťák, pevné hranice parťáka platí i pro něj.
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
        return $this->kind === ActorKind::Tradesman || ($this->kind === ActorKind::Assistant && $this->id !== null);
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
