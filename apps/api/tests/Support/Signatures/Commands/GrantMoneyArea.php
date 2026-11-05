<?php

namespace Tests\Support\Signatures\Commands;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use Tests\Support\Risk\GrantedAreas;

/**
 * Povolení oblasti peníze: jen s podpisem. Skutečný zápis samostatnosti přinese #58; tady povolí
 * oblast v testovacích {@see GrantedAreas}, takže je vidět celý řetěz podpis → povolení → akce Báry.
 */
final readonly class GrantMoneyArea implements AlwaysConfirm, ConcernsNoCustomer, RequiresSignature
{
    // TODO(#58): skutečný zápis povolení musí ve zprávě vázat jednorázový objekt (třeba návrh), jinak
    // jde tentýž podpis přehrát s novým klíčem idempotence ({@see RequiresSignature::signedMessage()}).
    public function signedMessage(Actor $actor): string
    {
        return self::class.':'.$actor->companyId;
    }

    public function handle(ActionContext $context): array
    {
        GrantedAreas::$granted = true;

        return ['granted' => true];
    }
}
