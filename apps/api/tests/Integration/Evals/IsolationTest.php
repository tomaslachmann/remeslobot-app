<?php

use App\Domain\Evals\Running\Isolation\EvalTransport;
use App\Domain\Evals\Running\Isolation\Isolation;
use App\Domain\Rooms\Channels\Transports;

/*
 * Izolace eval sady platí jen po dobu sady: potom má proces zase svou frontu a skutečné
 * odeslání kanálů, i když sada spadla.
 */

it('po dobu sady jde všechno do prázdné fronty a kanály nic nepošlou', function () {
    $during = app(Isolation::class)->during(fn () => [config('queue.default'), app(Transports::class)->find('sms')]);

    expect($during[0])->toBe('evals')
        ->and(config('queue.connections.evals.driver'))->toBe('null')
        ->and($during[1])->toBeInstanceOf(EvalTransport::class);
});

it('frontu i skutečné odeslání kanálů vrátí i po pádu sady', function () {
    $queue = config('queue.default');
    $sms = app(Transports::class)->find('sms');

    expect(fn () => app(Isolation::class)->during(fn () => throw new RuntimeException('Sada spadla.')))
        ->toThrow(RuntimeException::class, 'Sada spadla.');

    expect(config('queue.default'))->toBe($queue)
        ->and(app(Transports::class)->find('sms'))->not->toBeInstanceOf(EvalTransport::class)
        ->and(get_class(app(Transports::class)->find('sms')))->toBe(get_class($sms));
});
