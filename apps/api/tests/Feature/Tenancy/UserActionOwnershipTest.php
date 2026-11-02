<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Akce\RejectUser;
use Tests\Support\Akce\UpdateUserName;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Firmy;

it('zapíše uživatelskou akci bez jakékoli firmy', function () {
    $user = Firmy::user();
    $result = app(Actions::class)->run(Actor::user($user->id), new UpdateUserName($user->id, 'Nové jméno'));
    expect($result->data)->toBe(['updated' => 1]);
});

it('uživatelské akce a jejich vstupy nikdy neloguje do firmy', function () {
    [$a] = Firmy::dve();
    $user = Firmy::user();
    $private = new UpdateUserName($user->id, 'Soukromé jméno');
    expect(fn () => app(Actions::class)->run(Actor::system($a->id), $private))->toThrow(LogicException::class, 'Vlastník akce');
    $first = app(Actions::class)->run(Actor::user($user->id), $private, 'profile');
    $again = app(Actions::class)->run(Actor::user($user->id), $private, 'profile');
    expect($first->ok())->toBeTrue()->and($again->replayed)->toBeTrue();
    expect(CompanyContext::run($a->id, fn () => DB::table('action_invocations')->whereRaw('input::text like ?', ['%Soukromé jméno%'])->count()))->toBe(0);
    expect(UserContext::run($user->id, fn () => DB::table('user_action_invocations')->where('idempotency_key', 'profile')->count()))->toBe(1);
});

it('nelze vnořit uživatelskou akci do firemní transakce', function () {
    [$company] = Firmy::dve();
    $user = Firmy::user();
    $outer = new class($user->id) implements Action
    {
        public function __construct(public string $userId) {}

        public function handle(ActionContext $context): array
        {
            app(Actions::class)->run(Actor::user($this->userId), new UpdateUserName($this->userId, 'X'));

            return [];
        }
    };
    expect(fn () => app(Actions::class)->run(Actor::system($company->id), $outer))->toThrow(LogicException::class, 'různých vlastníků');
});

it('firemní příkaz odmítne osobní údaje účtu dřív než je zapíše do logu', function () {
    [$company] = Firmy::dve();
    $command = new VlozRadek('irrelevant', [
        'device' => ['pushToken' => 'soukromy-token'],
    ]);
    expect(fn () => app(Actions::class)->run(Actor::system($company->id), $command))
        ->toThrow(LogicException::class, 'Osobní údaje účtu');
    expect(CompanyContext::run($company->id, fn () => DB::table('action_invocations')->whereRaw('input::text like ?', ['%soukromy-token%'])->count()))->toBe(0);
});

it('firemní záznam odmítne různé zápisy údajů účtu', function (array $privateInput) {
    [$company] = Firmy::dve();
    $command = new VlozRadek('irrelevant', $privateInput);
    expect(fn () => app(Actions::class)->run(Actor::system($company->id), $command))
        ->toThrow(LogicException::class, 'Osobní údaje účtu');
})->with([
    'e-mail účtu' => [['account' => ['email' => 'account@example.test']]],
    'token poskytovatele' => [['IDToken' => 'secret']],
    'klíč zařízení' => [['signing_public_key' => 'secret']],
]);

it('odmítnutá uživatelská akce má stejný kontrakt a opakování jako firemní akce', function () {
    $user = Firmy::user();
    $action = new RejectUser;
    $first = app(Actions::class)->run(Actor::user($user->id), $action, 'rejected-user');
    $again = app(Actions::class)->run(Actor::user($user->id), $action, 'rejected-user');
    expect($first->outcome)->toBe(Outcome::Rejected)
        ->and($first->data)->toBe(['code' => 'invalid_user_input'])
        ->and($again->invocationId)->not->toBe($first->invocationId)
        ->and(UserContext::run($user->id, fn () => DB::table('user_action_invocations')->where('idempotency_key', 'rejected-user')->count()))->toBe(2);
});

it('uživatelský záznam přijímá stejné výsledky akce jako firemní', function () {
    $check = (string) DB::scalar("select pg_get_constraintdef(oid) from pg_constraint where conname = 'user_action_invocations_outcome_check'");
    preg_match_all("/'([^']+)'/", $check, $values);
    expect($values[1])->toEqualCanonicalizing(array_column(Outcome::cases(), 'value'));
});

it('povolí obecné klíče, které nejsou údaji účtu', function () {
    [$company] = Firmy::dve();
    $result = app(Actions::class)->run(Actor::system($company->id), new class implements Action
    {
        public string $publicKey = 'bank-certificate';

        public string $privateKey = 'other-key';

        public function handle(ActionContext $context): array
        {
            return [];
        }
    });
    expect($result->ok())->toBeTrue();
});
