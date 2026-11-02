<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Drivers;
use App\Domain\Ai\Internal\Fake\FakeDriver;
use App\Domain\Ai\ModelFailed;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Identifiers\Phone\PhoneType;
use App\Domain\Rooms\Screening\SenderScreens;
use Tests\Support\Rooms\BlockedSenders;

it('neznámé jméno zachová doménovou výjimku a zprávu', function () {
    expect(fn () => (new Drivers([]))->get('missing'))->toThrow(ModelFailed::class, 'Neznámý ovladač modelu `missing` v config/ai.php.')
        ->and(fn () => (new IdentifierTypes([]))->identify('fax', 'value'))->toThrow(InvalidIdentifier::class, 'Neznámý druh identifikátoru fax.');
});

it('převedené registry odmítnou moduly nesprávného typu i duplicitní jména', function () {
    expect(fn () => new Drivers([new stdClass]))->toThrow(LogicException::class, 'neimplementuje')
        ->and(fn () => new IdentifierTypes([new stdClass]))->toThrow(LogicException::class, 'neimplementuje')
        ->and(fn () => new SenderScreens([new stdClass]))->toThrow(LogicException::class, 'neimplementuje')
        ->and(fn () => new Drivers([new FakeDriver(new FakeModel), new FakeDriver(new FakeModel)]))->toThrow(LogicException::class, 'registrovaný dvakrát')
        ->and(fn () => new IdentifierTypes([new PhoneType, new PhoneType]))->toThrow(LogicException::class, 'registrovaný dvakrát')
        ->and(fn () => new SenderScreens([new BlockedSenders([], 'private_contact'), new BlockedSenders([], 'private_contact')]))->toThrow(LogicException::class, 'registrovaný dvakrát');
});
