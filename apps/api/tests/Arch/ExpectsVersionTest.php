<?php

use App\Domain\Actions\ExpectsVersion;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use Tests\Support\Arch\ActionTypes;

/*
 * Konflikt verze (409) vrací API jen u akce, která nese očekávanou verzi agregátu (#341). Že akce se
 * značkou `ExpectsVersion` vlastnost `expectedVersion` má, vynutí rozhraní samo (vlastnost
 * v rozhraní); test hlídá druhý směr: akce s vlastností `expectedVersion` bez značky by konflikt
 * vrátit mohla, ale `ActionFailure::from` by ji nepřijal a 409 by v kontraktu chyběla.
 */
test('akce s očekávanou verzí (expectedVersion) má značku ExpectsVersion', function () {
    $expecting = array_values(array_filter(ActionTypes::all(), fn (string $class) => property_exists($class, 'expectedVersion')));
    $unmarked = array_values(array_filter($expecting, fn (string $class) => ! is_subclass_of($class, ExpectsVersion::class)));

    expect($expecting)->toContain(ConfirmCompanyDetails::class)
        ->and($unmarked)->toBe([]);
});
