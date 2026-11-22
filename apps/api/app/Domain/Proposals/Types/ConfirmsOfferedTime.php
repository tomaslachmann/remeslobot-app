<?php

namespace App\Domain\Proposals\Types;

use App\Support\Time\TimeRange;

/**
 * Karta, na které řemeslník tlačítkem potvrdí čas termínu, který pak Bára zákazníkovi nabídne (#1073, review #1389
 * S3). Schopnost má druh návrhu, který ji předá obsahu karty, i obsah sám; kdo ji nemá, žádný čas nepotvrzuje.
 * Jestli se příkaz karty provedl, hlídá volající podle vyřízení karty.
 */
interface ConfirmsOfferedTime
{
    /**
     * Termín a čas, který odpověď `$answer` na kartě s obsahem `$payload` potvrdila tlačítkem; vlastní slova, jiná
     * možnost nebo nečitelný obsah: `null`.
     *
     * @param  array<string, mixed>  $payload  uložený obsah
     * @param  array<string, mixed>  $answer  uložená odpověď
     * @return array{appointment_id: string, parts: non-empty-list<TimeRange>}|null
     */
    public function confirmedTime(array $payload, array $answer): ?array;
}
