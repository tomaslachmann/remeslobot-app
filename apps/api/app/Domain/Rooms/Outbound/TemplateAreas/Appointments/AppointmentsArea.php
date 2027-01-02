<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\Appointments;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesTopic;
use App\Domain\Rules\Kinds\AreaWords;
use App\Domain\Rules\Kinds\Spoken;

/**
 * Oblast termínů: každá šablona o termínu, ať něco slibuje, nebo ne (potvrzený termín, „ozvu se do …“, připomenutí
 * zítřka, omluva), a úkony s termínem. Na potvrzení, dokud ji nepovolí dohoda; nová firma má výchozí „jednej sama“.
 */
final readonly class AppointmentsArea implements ConfirmUntilGranted, DescribesTopic
{
    public const string NAME = 'appointments';

    public function name(): string
    {
        return self::NAME;
    }

    public function about(): string
    {
        return 'o termínech';
    }

    /** TODO(#746): text bez evalu. */
    public function topicAbout(): string
    {
        return 'termínů';
    }

    /**
     * Značkou je i sama oblast: dohoda o termínech tak pouští i šablony, které do ní patří (brána se na ně ptá třídou
     * oblasti). Zakladatel 25. 12. 2026: „i neutralni sablony ma ridit dohoda“ a „vsechny akce jsou rizene dohodou“.
     */
    public function markers(): array
    {
        return [InAppointmentsArea::class, self::class];
    }

    public function words(): AreaWords
    {
        return AreaWords::about($this->about(), 'u termínů', new Spoken('termíny vyřizoval{a} {sama}', 'termíny vyřizuju {sama}'));
    }
}
