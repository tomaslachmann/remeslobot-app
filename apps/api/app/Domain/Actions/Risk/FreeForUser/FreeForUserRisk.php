<?php

namespace App\Domain\Actions\Risk\FreeForUser;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGrantedRisk;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Actions\Risk\RiskDecision;
use Closure;

/**
 * Kontakty a zakázky: kdo jedná za uživatele (řemeslník, parťák v rozhovoru s ním), je zapíše
 * rovnou. Zakladatel 3. 11. 2026 k otázce „Kontakty a zakázky v chatu s tebou“: „Ano, rovnou“.
 * Parťák, který za uživatele nejedná (rozhovor se zákazníkem), se ptá jako u třídy
 * {@see ConfirmUntilGrantedRisk}, dokud mu řemeslník oblast nepovolí. Data lidí zákazník nezmění
 * i tak: typ k tomu deklaruje i `CustomerNever`.
 */
final readonly class FreeForUserRisk implements RiskClass
{
    public function __construct(private ConfirmUntilGrantedRisk $untilGranted = new ConfirmUntilGrantedRisk) {}

    public function name(): string
    {
        return 'free_for_user';
    }

    public function markers(): array
    {
        return [FreeForUser::class];
    }

    public function decide(Actor $actor, Closure $granted): RiskDecision
    {
        return $actor->actsForUser() ? RiskDecision::execute($this->name()) : $this->untilGranted->decide($actor, $granted)->as($this->name());
    }
}
