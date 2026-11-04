<?php

namespace App\Domain\Users\SignIn;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\AcceptMembership;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Actions\CreateCompany;
use App\Domain\Company\MembershipRole;
use App\Domain\Subscriptions\Actions\StartSubscription;
use App\Domain\Subscriptions\Periods\Month\MonthlyBilling;
use App\Domain\Subscriptions\Plans\Assistant\AssistantPlan;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\Actions\AddVerifiedIdentity;
use App\Domain\Users\Actions\RegisterUser;
use App\Domain\Users\Consents\GivenConsents;
use App\Domain\Users\DeviceInfo;
use App\Domain\Users\Methods\SignInMethod;
use App\Domain\Users\Methods\SignInMethods;
use App\Domain\Users\Profile;
use App\Domain\Users\SignInSettings;
use App\Support\Database\Transaction;
use App\Support\Tenancy\UserContext;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Přihlášení a registrace (#13, ADR 0035). Způsob přihlášení ověří identitu, uživatele
 * najde jen úzká funkce podle ověřeného identifikátoru (#100). Neznámý uživatel se
 * zaregistruje, jen když dal všechny povinné souhlasy, a zároveň vznikne firma s ním jako
 * vlastníkem. Vše ostatní běží v `UserContext::run` uživatele a zapisuje `Actor::user`.
 */
final readonly class SignIn
{
    public function __construct(
        private Actions $actions,
        private SignInMethods $methods,
        private AccessTokens $tokens,
    ) {}

    /**
     * @param  array<string, mixed>  $credentials
     * @param  GivenConsents  $consents  souhlasy a texty obrazovky registrace; posuzují se jen při registraci
     *
     * @throws SignInRejected
     */
    public function enter(string $method, array $credentials, SignInOrigin $origin, DeviceInfo $device, GivenConsents $consents, ?string $name = null): SignInResult
    {
        $signInMethod = $this->methods->get($method);

        // Transakce až kolem přihlášení: odmítnutý pokus (špatný kód) musí zůstat zapsaný.
        return $this->onceMore(fn (): SignInResult => $signInMethod->verify(
            $credentials,
            $origin,
            fn (string $identifier): SignInResult => Transaction::run(fn (): SignInResult => $this->signIn($signInMethod, $identifier, $device, $consents, $name)),
        ));
    }

    /**
     * Doplní přihlášenému uživateli (v jeho `UserContext::run`) ověřenou identitu dalším
     * způsobem, typicky telefon po registraci přes Apple či Google.
     *
     * @param  array<string, mixed>  $credentials
     *
     * @throws SignInRejected
     */
    public function link(string $method, array $credentials, SignInOrigin $origin): void
    {
        $signInMethod = $this->methods->get($method);
        $userId = UserContext::active();
        $signInMethod->verify($credentials, $origin, function (string $identifier) use ($signInMethod, $userId) {
            $owner = $this->find($signInMethod, $identifier);
            if ($owner !== null && $owner !== $userId) {
                throw SignInRejected::identityTaken();
            }
            if ($owner === null) {
                $this->asVerified($signInMethod->name(), $identifier, fn () => $this->succeeded(
                    $this->actions->run(Actor::user($userId), new AddVerifiedIdentity($signInMethod->name(), $identifier)),
                ));
            }
        });
    }

    /** @throws SignInRejected */
    private function signIn(SignInMethod $method, string $identifier, DeviceInfo $device, GivenConsents $consents, ?string $name): SignInResult
    {
        $existing = $this->find($method, $identifier);
        $userId = $existing ?? (string) Str::uuid7();

        return UserContext::run($userId, function () use ($existing, $userId, $method, $identifier, $device, $consents, $name) {
            if ($existing === null) {
                $this->register($userId, $method->name(), $identifier, $consents, $name);
            }

            return new SignInResult($this->tokens->issue($userId, $device), $userId, $existing === null, Profile::missing());
        });
    }

    /** Jediné hledání uživatele před přihlášením: úzká funkce `SECURITY DEFINER` (#100). */
    private function find(SignInMethod $method, string $identifier): ?string
    {
        $function = DB::getQueryGrammar()->wrap('find_user_id_by_'.$method->name());
        $userId = DB::scalar("select public.{$function}(?)", [$identifier]);

        return is_string($userId) ? $userId : null;
    }

    /** @throws SignInRejected */
    private function register(string $userId, string $kind, string $identifier, GivenConsents $consents, ?string $name): void
    {
        $this->asVerified($kind, $identifier, fn () => $this->succeeded(
            $this->actions->run(Actor::user($userId), new RegisterUser($kind, $identifier, $consents, $name)),
        ));

        // Firma, členství a role jsou data firmy: zapisuje je akce firmy za nového vlastníka.
        // Zástupný název a slug do hotového onboardingu (#75), který název dodá (rozhodnutí v #13).
        $owner = Actor::tradesman((string) Str::uuid7(), $userId);
        $this->succeeded($this->actions->run($owner, new CreateCompany(
            SignInSettings::text('company.slug_prefix').Str::lower(Str::random(12)), SignInSettings::text('company.placeholder_name'),
        )));
        $membership = $this->succeeded($this->actions->run($owner, new AddMember($userId, MembershipRole::Owner->value)));
        $membershipId = $membership->data['membership_id'] ?? null;
        $this->succeeded($this->actions->run($owner, new AcceptMembership(is_string($membershipId) ? $membershipId : '')));
        // Předplatné vzniká s firmou (#317): jediný tarif Parťák, měsíční platba, zkušební období.
        $this->succeeded($this->actions->run($owner, new StartSubscription(AssistantPlan::NAME, MonthlyBilling::NAME)));
    }

    /** @throws SignInRejected */
    private function succeeded(Result $result): Result
    {
        return $result->ok() ? $result : throw SignInRejected::fromResult($result);
    }

    /**
     * Zápis identity, kterou v této transakci ověřil způsob přihlášení: jen s příznakem
     * `app.verified_identity` ji politika `user_identity_verified` pustí do `user_identities`.
     * Po chybě příznak vrátí rollback transakce.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     *
     * @param-immediately-invoked-callable $write
     */
    private function asVerified(string $kind, string $identifier, Closure $write): mixed
    {
        DB::select("select set_config('app.verified_identity', ?, true)", ["{$kind}:{$identifier}"]);
        $result = $write();
        DB::select("select set_config('app.verified_identity', '', true)");

        return $result;
    }

    /**
     * Souběžná registrace téhož identifikátoru: druhou odmítne unikát ověřených identit,
     * celá transakce se vrátí (kód z SMS se nespotřebuje) a druhý pokus uživatele najde.
     *
     * @template T
     *
     * @param  Closure(): T  $attempt
     * @return T
     *
     * @param-immediately-invoked-callable $attempt
     */
    private function onceMore(Closure $attempt): mixed
    {
        try {
            return $attempt();
        } catch (UniqueConstraintViolationException) {
            return $attempt();
        }
    }
}
