<?php

use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\ForgettableRecordInput;
use App\Domain\Actions\InvocationInput;
use App\Domain\Contacts\Actions\ForgetHeldMessages;
use App\Domain\Contacts\Actions\HoldContactMessage;
use App\Domain\Contacts\Actions\ResolveContactConflict;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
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
    $approved = [RememberMemory::class, SyncContacts::class, SetContactPrivacy::class, ResolveContactConflict::class, HoldContactMessage::class, ForgetHeldMessages::class, SetPersonBillingDetails::class, SetSignedPersonBillingDetails::class];
    $forgettable = array_values(array_filter(ActionTypes::all(), fn (string $type) => is_a($type, ForgettableInput::class, true)));

    expect($forgettable)->toEqualCanonicalizing($approved);
});

// Užší značka: jen vstup jednoho záznamu, ostatní záznamy téhož typu zůstávají (#907).
test('vstup jednoho záznamu příkazu jde vyprázdnit jen u schváleného seznamu akcí', function () {
    $approved = [RaiseProposal::class];
    $forgettable = array_values(array_filter(ActionTypes::all(), fn (string $type) => is_a($type, ForgettableRecordInput::class, true)));

    expect($forgettable)->toEqualCanonicalizing($approved);
});

arch('vstup příkazu vyprazdňuje jen modul paměti')
    ->expect(InvocationInput::class)
    ->toOnlyBeUsedIn(['App\Domain\Memories', 'App\Domain\Contacts', 'Tests']);
