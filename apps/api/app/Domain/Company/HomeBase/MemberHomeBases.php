<?php

namespace App\Domain\Company\HomeBase;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Geocoding\Geocoding;
use App\Domain\Geocoding\GeocodingStatus;
use App\Domain\Location\GeoPoint;
use App\Support\Database\OutsideTransaction;
use App\Support\Tenancy\CompanyContext;
use LogicException;

/**
 * Výchozí místo člena s polohou z geocodingu (#819). Geocoding volá síť, proto tu běží mimo
 * transakci a před akcí: akce {@see SetHomeBase} pak jen zapíše, co se zjistilo (stejně jako
 * údaje z registru u `ConfirmCompanyDetails`).
 */
final readonly class MemberHomeBases
{
    private const string NETWORK = 'volá síť (geocoding), nesmí běžet v otevřené transakci';

    public function __construct(
        private Actions $actions,
        private Geocoding $geocoding,
    ) {}

    /**
     * Uloží členovi výchozí místo, které řekl. `$placeId` je návrh geocodingu, který člen
     * potvrdil; uloží se jen tehdy, když ho geocoding ověří jako místo. Když neodpoví nebo místo
     * nezná, zůstane adresa bez polohy a člen o nic nepřijde: `located` ve výsledku je `false`
     * a `unlocated_reason` říká proč (`unavailable`, nebo `not_found`), aby Bára věděla, jestli
     * to má zkusit později, nebo se zeptat znovu. U místa s polohou a bez návrhu je `null`.
     * Mezi návrhy tu nikdo nevybírá, to je rozhovor s členem (ADR 0041).
     *
     * Opakování se stejným klíčem:
     * - Hotový požadavek (úspěch nebo konflikt verze) se geocodingu neptá a vrátí uložený výsledek
     *   bez `unlocated_reason`. Pozná se podle adresy a verze, `$placeId` se neporovnává: hotový
     *   požadavek s jiným `$placeId` vrátí starý výsledek.
     * - Odmítnutý požadavek se ptá geocodingu znovu. Když ten mezitím odpoví jinak (napoprvé
     *   neodpověděl, teď místo ověří), má příkaz jiný vstup než pod klíčem uložený a skončí
     *   `IdempotencyKeyConflict`.
     *
     * Z rozhovoru ji nevolá: tam je zápis až po souhlasu na kartě, geocoding proběhne před ní ({@see self::check()}).
     *
     * @throws IdempotencyKeyConflict klíč patří jinému příkazu nebo témuž s jiným výsledkem geocodingu
     */
    public function confirm(Actor $actor, string $address, ?string $placeId, int $expectedVersion, ?string $idempotencyKey = null): Result
    {
        OutsideTransaction::assert('MemberHomeBases::confirm', self::NETWORK);
        if ($idempotencyKey !== null) {
            $completed = $this->actions->completedWith($actor, SetHomeBase::class, $idempotencyKey, [
                'homeBase' => ['address' => $address],
                'expectedVersion' => $expectedVersion,
            ]);
            if ($completed !== null) {
                return $completed;
            }
        }
        $companyId = $actor->companyId ?? throw new LogicException('Výchozí místo patří členství ve firmě, aktér musí mít firmu.');
        $check = $this->check($companyId, $address, $placeId);
        $result = $this->actions->run($actor, new SetHomeBase($check->homeBase, $expectedVersion), $idempotencyKey);
        if (! $result->ok()) {
            return $result;
        }

        return new Result($result->outcome, $result->invocationId, [
            ...$result->data,
            'unlocated_reason' => $check->unlocatedReason(),
        ], $result->reason, $result->replayed);
    }

    /**
     * Ověří u geocodingu, jestli potvrzený návrh `$placeId` je místo, a složí z něj výchozí místo, které se smí uložit:
     * s odkazem jen u ověřeného místa, jinak jen adresa. Nic nezapisuje, proto z něj jde založit i návrh k odsouhlasení
     * (karta, jejíž zápis běží v transakci, geocoding volat nesmí). Volá síť, jako {@see self::confirm()}.
     */
    public function check(string $companyId, string $address, ?string $placeId): HomeBaseCheck
    {
        OutsideTransaction::assert('MemberHomeBases::check', self::NETWORK);
        // Stejně čistý odkaz, jaký akce uloží, aby se ověřovalo totéž místo.
        $placeId = TradesmanProfile::clean($placeId);
        $status = $placeId === null ? null : CompanyContext::actingFor($companyId, fn () => $this->geocoding->place($placeId)->status);

        return new HomeBaseCheck(new HomeBase($address, $status === GeocodingStatus::Resolved ? $placeId : null), $status);
    }

    /**
     * Poloha výchozího místa pro výpočet dojezdů, nebo `null`, když ji místo nemá nebo ji
     * geocoding teď nevrátí. U odkazu na ověřené místo volá síť: nepatří dovnitř transakce,
     * tedy ani do `CompanyContext::run()`; místo si volající přečte předem (`Membership::homeBase()`).
     *
     * TODO(#143): odtud vezmou dojezdy polohu, odkud člen vyjíždí (`Appointments\Travel\WindowTravel`
     * zatím počítá jen sousední termíny dne); výchozí místa naplňuje rozhovor (`propose_home_base`, #870).
     */
    public function location(string $companyId, HomeBase $homeBase): ?GeoPoint
    {
        OutsideTransaction::assert('MemberHomeBases::location', self::NETWORK);
        $placeId = $homeBase->placeId;
        if ($placeId === null) {
            return $homeBase->point;
        }

        return CompanyContext::actingFor($companyId, fn () => $this->geocoding->location($placeId))->point;
    }
}
