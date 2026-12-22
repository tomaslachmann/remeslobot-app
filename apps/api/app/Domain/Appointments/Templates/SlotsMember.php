<?php

namespace App\Domain\Appointments\Templates;

use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/**
 * Tvrzení šablon termínů (CONTEXT: Tvrzení, #231): člen firmy, z jehož kalendáře jsou nabízené jiné časy
 * ({@see AlternativeTimes}). Do textu nejde; zpráva ho nese v řádku ({@see self::recorded()}), ať přeověření před
 * odesláním (`SlotsStillFreeRecheck`) ví, čí kalendář se ptát, bez ohledu na to, kdo zprávu poslal a jaký má klíč
 * (review #1349 kolo 3 L1). Skládá ho ten, kdo šablonu posílá, z člena termínu (`appointments.worker_user_id`).
 *
 * Nese jen ID uživatele jako UUID: strukturovaný identifikátor, ne text (bílá listina hodnot v `OutboundBoundaryTest`).
 */
final readonly class SlotsMember implements TemplateClaim
{
    /** Druh tvrzení v řádku zprávy (`room_messages.claims`). */
    public const string KIND = 'slots_member';

    private function __construct(private UuidInterface $userId) {}

    /** @param  string  $userId  ID uživatele člena; co není UUID, vyhodí chybu (chyba volajícího, ne odmítnutí) */
    public static function of(string $userId): self
    {
        return new self(Uuid::fromString($userId));
    }

    /**
     * Tvrzení, jak ho nese řádek zprávy.
     *
     * @return array{kind: string, user_id: string}
     */
    public function recorded(): array
    {
        return ['kind' => self::KIND, 'user_id' => $this->userId->toString()];
    }
}
