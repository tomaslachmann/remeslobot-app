<?php

namespace App\Domain\Company\HomeBase;

use App\Domain\Geocoding\GeocodingStatus;

/**
 * Výchozí místo po ověření u geocodingu ({@see MemberHomeBases::check()}): místo, které se smí uložit, a jak ověření
 * dopadlo. `$status` je `null`, když člen žádný návrh geocodingu nepotvrdil (není co ověřovat).
 */
final readonly class HomeBaseCheck
{
    public function __construct(public HomeBase $homeBase, public ?GeocodingStatus $status) {}

    /** Místo je ověřené, má odkaz na místo s polohou. */
    public function located(): bool
    {
        return $this->homeBase->placeId !== null;
    }

    /** Proč místo nemá polohu (`unavailable`, `not_found`); `null`, když ji má nebo se nic neověřovalo. */
    public function unlocatedReason(): ?string
    {
        return $this->located() ? null : $this->status?->value;
    }
}
