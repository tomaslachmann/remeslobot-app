<?php

namespace Tests\Support\Outbound;

use App\Domain\Rooms\Outbound\Templates\TemplateClaim;
use Carbon\CarbonImmutable;

/** Tvrzení jen pro testy šablon (#215): čas návštěvy ze záznamu. */
final readonly class VisitTime implements TemplateClaim
{
    public function __construct(public CarbonImmutable $at) {}
}
