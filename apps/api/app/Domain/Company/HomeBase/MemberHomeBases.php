<?php

namespace App\Domain\Company\HomeBase;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\SetHomeBase;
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
    public function __construct(
        private Actions $actions,
        private Geocoding $geocoding,
    ) {}

    /**
     * Uloží členovi výchozí místo, které řekl. `$placeId` je návrh geocodingu, který člen
     * potvrdil; uloží se jen tehdy, když ho geocoding ověří jako místo. Když neodpoví nebo místo
     * nezná, zůstane adresa bez polohy a člen o nic nepřijde (`located` ve výsledku je `false`).
     * Mezi návrhy tu nikdo nevybírá, to je rozhovor s členem (ADR 0041).
     *
     * Opakování hotového požadavku se stejným klíčem se geocodingu neptá a vrátí uložený výsledek.
     *
     * TODO(#870): volá krok seznámení, až se Bára člena zeptá, odkud vyjíždí.
     *
     * @throws IdempotencyKeyConflict klíč patří jinému příkazu
     */
    public function confirm(Actor $actor, string $address, ?string $placeId, int $expectedVersion, ?string $idempotencyKey = null): Result
    {
        OutsideTransaction::assert('MemberHomeBases::confirm');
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
        $verified = $placeId !== null && CompanyContext::actingFor(
            $companyId, fn () => $this->geocoding->place($placeId)->status === GeocodingStatus::Resolved,
        );

        return $this->actions->run($actor, new SetHomeBase(new HomeBase($address, $verified ? $placeId : null), $expectedVersion), $idempotencyKey);
    }

    /**
     * Poloha výchozího místa pro výpočet dojezdů, nebo `null`, když ji místo nemá nebo ji
     * geocoding teď nevrátí. U odkazu na ověřené místo volá síť: nepatří dovnitř transakce,
     * tedy ani do `CompanyContext::run()`; místo si volající přečte předem (`Membership::homeBase()`).
     *
     * TODO(#143): odtud berou dojezdy polohu, odkud člen vyjíždí.
     */
    public function location(string $companyId, HomeBase $homeBase): ?GeoPoint
    {
        $placeId = $homeBase->placeId;
        if ($placeId === null) {
            return $homeBase->point;
        }
        $location = CompanyContext::actingFor($companyId, fn () => $this->geocoding->location($placeId));

        return $location->latitude !== null && $location->longitude !== null
            ? new GeoPoint($location->latitude, $location->longitude)
            : null;
    }
}
