<?php

use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\ForgettableRecordInput;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\PersonalInput;
use App\Domain\Contacts\Actions\ResolveContactConflict;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Jobs\Actions\AddJobContact;
use App\Domain\Jobs\Actions\AdvanceJobStatus;
use App\Domain\Jobs\Actions\CreateJob;
use App\Domain\Jobs\Actions\KeepEnquiryBrief;
use App\Domain\Jobs\Actions\OpenEnquiry;
use App\Domain\Jobs\Actions\OverrideJobStatus;
use App\Domain\Jobs\Actions\RenameJob;
use App\Domain\Jobs\Actions\SetJobSite;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Actions\SetSignedPersonBillingDetails;
use App\Domain\Proposals\Actions\RaiseProposal;
use Tests\Support\Arch\ActionTypes;

/*
 * Vstup záznamu příkazu je auditní stopa a vyprázdnit jde jen u akcí, které nesou text ke
 * skutečnému zapomenutí (#284). Seznam je schválený: každý další nositel je vidět v diffu
 * a v review, stejně jako modul, který vyprázdnění volá.
 */
test('vstup příkazu jde vyprázdnit jen u schváleného seznamu akcí', function () {
    $approved = [RememberMemory::class, SyncContacts::class, SetContactPrivacy::class, ResolveContactConflict::class, SetPersonBillingDetails::class, SetSignedPersonBillingDetails::class];
    $forgettable = array_values(array_filter(ActionTypes::all(), fn (string $type) => is_a($type, ForgettableInput::class, true)));

    expect($forgettable)->toEqualCanonicalizing($approved);
});

// Užší značka: jen vstup jednoho záznamu, ostatní záznamy téhož typu zůstávají (#907).
test('vstup jednoho záznamu příkazu jde vyprázdnit jen u schváleného seznamu akcí', function () {
    $approved = [RaiseProposal::class];
    $forgettable = array_values(array_filter(ActionTypes::all(), fn (string $type) => is_a($type, ForgettableRecordInput::class, true)));

    expect($forgettable)->toEqualCanonicalizing($approved);
});

// Užší redakce při výmazu člověka (#1570): akce sama jmenuje pole s osobními údaji, ostatní pole vstupu zůstávají.
test('pole vstupu příkazu jde redigovat jen u schváleného seznamu akcí', function () {
    $approved = [AddJobContact::class, AdvanceJobStatus::class, CreateJob::class, KeepEnquiryBrief::class, OpenEnquiry::class, OverrideJobStatus::class, RenameJob::class, SetJobSite::class];
    $personal = array_values(array_filter(ActionTypes::all(), fn (string $type) => is_a($type, PersonalInput::class, true)));

    expect($personal)->toEqualCanonicalizing($approved);
    foreach ($personal as $type) {
        // Pole musí být veřejná vlastnost akce, jinak by redakce do vstupu přidala nový klíč a nic nesmazala.
        expect(array_diff($type::personalInput(), array_keys(get_class_vars($type))))->toBe([], $type);
    }
});

/*
 * Pojistka proti zapomenuté akci (#1570, review PR #2266: `OpenEnquiry` značku neměla): akce zakázek, jejichž vstup
 * nese text nebo složenou hodnotu, je musí jmenovat v `personalInput()`. ID (`…Id`), čísla, příznaky a výčty text
 * nenesou. Výjimka má důvod.
 */
test('každé textové pole vstupu akce zakázek je označené jako osobní údaj', function () {
    $exceptions = ['sourceChannel' => 'název kanálu z registru JobSources, ne volný text'];
    $unmarked = [];
    foreach (array_filter(ActionTypes::all(), fn (string $type) => str_starts_with($type, 'App\\Domain\\Jobs\\Actions\\')) as $type) {
        $personal = is_a($type, PersonalInput::class, true) ? $type::personalInput() : [];
        foreach ((new ReflectionClass($type))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            $kind = $property->getType();
            $plain = $kind instanceof ReflectionNamedType && (in_array($kind->getName(), ['int', 'bool'], true) || enum_exists($kind->getName()));
            if (! $plain && ! str_ends_with($property->getName(), 'Id') && ! isset($exceptions[$property->getName()]) && ! in_array($property->getName(), $personal, true)) {
                $unmarked[] = "{$type}::\${$property->getName()}";
            }
        }
    }

    expect($unmarked)->toBe([]);
});

arch('vstup příkazu vyprazdňuje jen modul paměti, kontaktů a zakázek')
    ->expect(InvocationInput::class)
    ->toOnlyBeUsedIn(['App\Domain\Memories', 'App\Domain\Contacts', 'App\Domain\Jobs', 'Tests']);
