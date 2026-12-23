<?php

use App\Domain\Actions\ForgettableInput;
use App\Domain\Actions\ForgettableRecordInput;
use App\Domain\Actions\InvocationInput;
use App\Domain\Contacts\Actions\ResolveContactConflict;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Memories\Actions\RememberMemory;
use App\Domain\People\Actions\SetPersonBillingDetails;
use App\Domain\People\Actions\SetSignedPersonBillingDetails;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Actions\AnswerInConversation;
use App\Domain\Proposals\Actions\AnswerProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\RequestSignature;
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
    // Odpovědi na kartu nesou slova řemeslníka o zákazníkovi; vyprázdní je výmaz člověka (#296 díl C).
    $approved = [RaiseProposal::class, AnswerProposal::class, AnswerInConversation::class, AnswerCardBySentence::class, RequestSignature::class];
    $forgettable = array_values(array_filter(ActionTypes::all(), fn (string $type) => is_a($type, ForgettableRecordInput::class, true)));

    expect($forgettable)->toEqualCanonicalizing($approved);
});

// Krok výmazu návrhů (#296 díl C) vyprazdňuje vstup `RaiseProposal` karet vymazaného člověka.
arch('vstup příkazu vyprazdňuje jen modul paměti, kontaktů a krok výmazu návrhů')
    ->expect(InvocationInput::class)
    ->toOnlyBeUsedIn(['App\Domain\Memories', 'App\Domain\Contacts', 'App\Domain\Proposals\PersonErasure', 'Tests']);
