<?php

namespace App\Domain\Appointments\Templates;

use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Tvrzení šablon termínů (CONTEXT: Tvrzení, #215): začátek termínu a lhůta na jeho potvrzení, obojí
 * z termínu v databázi a v pásmu firmy. Skládá ho ten, kdo šablonu posílá ({@see in()}); šablona
 * sama na termín ani na firmu nesáhne, takže do textu nejde nic jiného než tyhle dva časy.
 */
final readonly class AppointmentTime implements TemplateClaim
{
    private function __construct(
        public CarbonImmutable $startsAt,
        public ?CarbonImmutable $confirmBy,
    ) {}

    /**
     * @param  CarbonImmutable|null  $confirmBy  lhůta na potvrzení termínu (`hold_expires_at`) té strany, na kterou termín čeká (zákazník u připomínky, řemeslník u „ještě ověřuju“); `null` = termín lhůtu nemá
     */
    public static function in(Timezone $timezone, CarbonImmutable $startsAt, ?CarbonImmutable $confirmBy = null): self
    {
        return new self($startsAt->setTimezone($timezone->name), $confirmBy?->setTimezone($timezone->name));
    }

    /** Pásmo firmy, ve kterém tvrzení čas nese. */
    public function timezone(): Timezone
    {
        return Timezone::fromStored($this->startsAt->getTimezone()->getName());
    }
}
