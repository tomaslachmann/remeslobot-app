<?php

use App\Domain\Actions\ExpectsVersion;
use App\Domain\Company\Actions\ConfirmCompanyDetails;
use App\Domain\Users\Actions\RecordOpenedDocument;
use Tests\Support\Arch\ActionTypes;

/*
 * Konflikt verze (409) vrací API jen u akce, která nese očekávanou verzi agregátu (#341). Značku
 * `ExpectsVersion` má proto právě akce s vlastností `expectedVersion`; na značku se váže
 * `ActionFailure::from`, takže 409 v kontraktu má jen endpoint, jehož akce konflikt vrátit může.
 */
test('značku ExpectsVersion má právě akce s očekávanou verzí (expectedVersion)', function () {
    $actions = ActionTypes::all();
    $expecting = array_values(array_filter($actions, fn (string $class) => property_exists($class, 'expectedVersion')));
    $marked = array_values(array_filter($actions, fn (string $class) => is_subclass_of($class, ExpectsVersion::class)));

    expect($marked)->toEqualCanonicalizing($expecting)
        ->and($marked)->toContain(ConfirmCompanyDetails::class)
        ->not->toContain(RecordOpenedDocument::class);
});
