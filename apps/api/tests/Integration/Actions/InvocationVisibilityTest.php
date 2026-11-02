<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Internal\InvocationLog;
use App\Domain\Actions\Outcome;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Tests\Support\Akce\Pocitadlo;
use Tests\Support\CistaDatabaze;
use Tests\Support\Firmy;

uses(CistaDatabaze::class);

it('neviditelný cizí záznam nelze dokončit ani vydávat za úspěšný', function () {
    [$a, $b] = Firmy::dve();
    $foreign = app(Actions::class)->run(Actor::system($a->id), new Pocitadlo);
    $own = app(Actions::class)->run(Actor::system($b->id), new Pocitadlo);
    $owner = DB::connection(Connections::OWNER);
    $owner->table('action_invocations')->whereIn('id', [$foreign->invocationId, $own->invocationId])->update(['outcome' => 'pending']);
    CompanyContext::run($b->id, function () use ($b, $foreign, $own) {
        DB::select("select set_config('app.in_action', ?, true)", [$b->id]);
        expect(fn () => InvocationLog::finish(Actor::system($b->id), $foreign->invocationId, Outcome::Ok))
            ->toThrow(RuntimeException::class, 'Záznam')
            ->and(InvocationLog::finish(Actor::system($b->id), $own->invocationId, Outcome::Ok)->ok())->toBeTrue()
            ->and(fn () => InvocationLog::finish(Actor::system($b->id), $own->invocationId, Outcome::Ok))->toThrow(RuntimeException::class, 'Záznam');
    });
    expect($owner->table('action_invocations')->where('id', $foreign->invocationId)->value('outcome'))->toBe('pending')
        ->and($owner->table('action_invocations')->where('id', $own->invocationId)->value('outcome'))->toBe('ok');
});
