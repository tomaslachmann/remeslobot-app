<?php

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Company\Actions\AcceptMembership;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Membership;
use App\Domain\Company\MembershipState;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\Companies;

it('neodhalí cizí účet jen přidáním členství bez souhlasu uživatele', function () {
    [$a, $b] = Companies::two();
    $victim = Companies::user();
    Companies::addMember($a, $victim);
    app(Actions::class)->run(Actor::system($b->id), new AddMember($victim->id, 'member'));

    expect(CompanyContext::run($b->id, fn () => DB::table('users')->where('id', $victim->id)->value('id')))->toBeNull();
});

it('pozvání může aktivovat pouze pozvaný aktér s vlastním kontextem', function () {
    [$a, $b] = Companies::two();
    $victim = Companies::user();
    $attacker = Companies::user();
    Companies::addMember($a, $victim);
    $invitation = app(Actions::class)->run(Actor::system($b->id), new AddMember($victim->id, 'member'));
    $membershipId = $invitation->data['membership_id'];
    $activate = new class($membershipId) implements Action, Free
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

it('firma nemůže rovnou založit aktivní členství cizího uživatele', function () {
    [$a, $b] = Companies::two();
    $victim = Companies::user();
    $attacker = Companies::user();
    Companies::addMember($a, $victim);
    $command = new InsertRow('memberships', [
        'id' => (string) Str::uuid7(),
        'company_id' => $b->id, 'user_id' => $victim->id,
        'role' => 'member', 'state' => 'active',
    ]);
    expect(fn () => UserContext::run($attacker->id, fn () => app(Actions::class)->run(
        Actor::tradesman($b->id, $attacker->id), $command,
    )))->toThrow(QueryException::class);
    expect(CompanyContext::run($b->id, fn () => DB::table('users')->where('id', $victim->id)->value('id')))->toBeNull();
});

it('načte člena i jeho uživatele běžným Eloquent dotazem v kontextu firmy', function () {
    [$company] = Companies::two();
    $user = Companies::user();
    Companies::addMember($company, $user);
    $membership = CompanyContext::run($company->id, fn () => Membership::query()->with('user')->firstOrFail());
    expect($membership->state)->toBe(MembershipState::Active)
        ->and($membership->user->id)->toBe($user->id)
        ->and(UserContext::run($user->id, fn () => User::find($user->id)?->id))->toBe($user->id);
});
