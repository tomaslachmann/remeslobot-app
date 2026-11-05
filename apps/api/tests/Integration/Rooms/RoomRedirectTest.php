<?php

use App\Domain\Company\Company;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Rooms;

uses(CleanDatabase::class);

function redirectRoom(Company $company, string $key): string
{
    return Rooms::receive($company, new IncomingMessage('sms', 'test', $key, 'H', conversationKey: $key))->roomId;
}

function pointRoom(string $from, string $to): void
{
    DB::connection(Connections::OWNER)->table('rooms')->where('id', $from)->update(['assigned_room_id' => $to]);
}

it('překlad projde celým řetězem přesměrování', function () {
    [$company] = Companies::two();
    [$first, $second, $last] = [redirectRoom($company, 'a'), redirectRoom($company, 'b'), redirectRoom($company, 'c')];
    pointRoom($first, $second);
    pointRoom($second, $last);

    expect(CompanyContext::run($company->id, fn () => RoomRedirect::resolve($first)->id))->toBe($last)
        ->and(CompanyContext::run($company->id, fn () => RoomRedirect::find($first)?->id))->toBe($last);
});

it('zmizelou místnost tolerantní překlad vrátí jako null, přísný ji odmítne', function () {
    [$company] = Companies::two();
    $gone = (string) Str::uuid7();

    CompanyContext::run($company->id, function () use ($gone) {
        expect(RoomRedirect::find($gone))->toBeNull()
            ->and(fn () => RoomRedirect::resolve($gone))->toThrow(ModelNotFoundException::class);
    });
});

it('cyklus přesměrování se neschová jako zmizelá místnost', function () {
    [$company] = Companies::two();
    [$first, $second] = [redirectRoom($company, 'a'), redirectRoom($company, 'b')];
    pointRoom($first, $second);
    pointRoom($second, $first);

    CompanyContext::run($company->id, function () use ($first) {
        expect(fn () => RoomRedirect::find($first))->toThrow(LogicException::class, 'Cyklus')
            ->and(fn () => app(CustomerOutbox::class)->canReplyTo($first, (string) Str::uuid7()))->toThrow(LogicException::class, 'Cyklus');
    });
});
