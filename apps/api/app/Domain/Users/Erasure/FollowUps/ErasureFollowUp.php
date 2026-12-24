<?php

namespace App\Domain\Users\Erasure\FollowUps;

use App\Support\Registry\Named;

/**
 * Co se má stát až po výmazu účtu (#1627). Údaj, který k tomu je potřeba, odloží výmaz v téže transakci (funkce
 * `account_erasure_payloads` v databázi) pod jménem modulu; {@see ErasureFollowUps} ho pustí a údaj smaže.
 */
interface ErasureFollowUp extends Named
{
    /**
     * Hotovo je, když neskončí výjimkou; jinak se to zkusí znovu. Výjimka nesmí nést `$payload`.
     */
    public function complete(string $payload): void;
}
