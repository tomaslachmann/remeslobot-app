<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\IdempotencyKeyConflict;
use Illuminate\Support\Str;
use Tests\Support\Actions\Counter;
use Tests\Support\Actions\ReturnData;
use Tests\Support\Companies;

it('klíč patří stejnému typu a aktérovi, včetně jeho druhu a identity', function (string $change) {
    [$company] = Companies::two();
    $id = (string) Str::uuid7();
    $original = Actor::tradesman($company->id, $id);
    $actor = match ($change) {
        'kind' => Actor::customerLink($company->id, $id),
        'id' => Actor::tradesman($company->id, (string) Str::uuid7()),
        default => $original,
    };
    $command = $change === 'type' ? new ReturnData : new Counter;
    $actions = app(Actions::class);
    $actions->run($original, new Counter, 'identity-key');

    expect(fn () => $actions->run($actor, $command, 'identity-key'))->toThrow(IdempotencyKeyConflict::class)
        ->and($actions->completed($actor, $command::class, 'identity-key'))->toBeNull()
        ->and(fn () => $actions->completedWith($actor, $command::class, 'identity-key', []))->toThrow(IdempotencyKeyConflict::class)
        ->and($actions->completed($original, Counter::class, 'identity-key')?->replayed)->toBeTrue()
        ->and($actions->completedWith($original, Counter::class, 'identity-key', [])?->replayed)->toBeTrue();
})->with(['jiný typ' => ['type'], 'jiný druh aktéra' => ['kind'], 'jiný aktér' => ['id']]);
