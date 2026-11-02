<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Outcome;
use App\Domain\Company\Actions\AcceptMembership;
use App\Domain\Company\Actions\AddMember;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Akce\RejectUser;
use Tests\Support\Akce\UpdateUserName;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\Firmy;

it('neodhalí cizí účet jen přidáním členství bez souhlasu uživatele', function () {
    [$a, $b] = Firmy::dve();
    $victim = Firmy::user();
    Firmy::clen($a, $victim);
    app(Actions::class)->run(Actor::system($b->id), new AddMember($victim->id, 'member'));

    expect(CompanyContext::run($b->id, fn () => DB::table('users')->where('id', $victim->id)->value('id')))->toBeNull();
});

it('zapíše uživatelskou akci bez jakékoli firmy', function () {
    $user = Firmy::user();
    $result = app(Actions::class)->run(Actor::user($user->id), new UpdateUserName($user->id, 'Nové jméno'));
    expect($result->data)->toBe(['updated' => 1]);
});

it('pozvání může aktivovat pouze pozvaný aktér s vlastním kontextem', function () {
    [$a, $b] = Firmy::dve();
    $victim = Firmy::user();
    $attacker = Firmy::user();
    Firmy::clen($a, $victim);
    $invitation = app(Actions::class)->run(Actor::system($b->id), new AddMember($victim->id, 'member'));
    $membershipId = $invitation->data['membership_id'];
    $activate = new class($membershipId) implements Action
    {
        public function __construct(public string $id) {}

        public function handle(ActionContext $context): array
        {
            DB::table('memberships')->where('id', $this->id)->update(['state' => 'active']);

            return [];
        }
    };
    expect(fn () => UserContext::run($attacker->id, fn () => app(Actions::class)->run(
        Actor::tradesman($b->id, $attacker->id), $activate,
    )))->toThrow(QueryException::class);
    expect(fn () => UserContext::run($victim->id, fn () => app(Actions::class)->run(
        Actor::system($b->id), $activate,
    )))->toThrow(QueryException::class);
    expect(CompanyContext::run($b->id, fn () => DB::table('users')->where('id', $victim->id)->value('id')))->toBeNull();
    UserContext::run($victim->id, fn () => app(Actions::class)->run(
        Actor::tradesman($b->id, $victim->id), new AcceptMembership($membershipId),
    ));
    expect(CompanyContext::run($b->id, fn () => DB::table('users')->where('id', $victim->id)->value('id')))->toBe($victim->id);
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

it('firma nemůže rovnou založit aktivní členství cizího uživatele', function () {
    [$a, $b] = Firmy::dve();
    $victim = Firmy::user();
    $attacker = Firmy::user();
    Firmy::clen($a, $victim);
    $command = new VlozRadek('memberships', [
        'id' => (string) Str::uuid7(),
        'company_id' => $b->id, 'user_id' => $victim->id,
        'role' => 'member', 'state' => 'active',
    ]);
    expect(fn () => UserContext::run($attacker->id, fn () => app(Actions::class)->run(
        Actor::tradesman($b->id, $attacker->id), $command,
    )))->toThrow(QueryException::class);
    expect(CompanyContext::run($b->id, fn () => DB::table('users')->where('id', $victim->id)->value('id')))->toBeNull();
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
