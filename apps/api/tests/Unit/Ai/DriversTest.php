<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Internal\Drivers;
use App\Domain\Ai\Internal\Fake\FakeDriver;
use App\Domain\Ai\ModelFailed;

it('neznámý ovladač hlásí jako selhání modelu se jménem z konfigurace', function () {
    expect(fn () => (new Drivers([]))->get('missing'))->toThrow(ModelFailed::class, 'Neznámý ovladač modelu `missing` v config/ai.php.');
});

it('registr ovladačů odmítne modul nesprávného typu i dva ovladače se stejným jménem', function () {
    expect(fn () => new Drivers([new stdClass]))->toThrow(LogicException::class, 'neimplementuje')
        ->and(fn () => new Drivers([new FakeDriver(new FakeModel), new FakeDriver(new FakeModel)]))->toThrow(LogicException::class, 'Ovladač modelu fake je registrovaný dvakrát');
});
