<?php

namespace App\Domain\Users\SignIn;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\AcceptMembership;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Actions\CreateCompany;
use App\Domain\Company\MembershipRole;
use App\Domain\Demo\DemoAccount;
use App\Domain\Demo\DemoGuard;
use App\Domain\Rules\Defaults\DefaultAgreements;
use App\Domain\Subscriptions\Actions\StartSubscription;
use App\Domain\Users\AccessTokens;
use App\Domain\Users\Actions\AddVerifiedIdentity;
use App\Domain\Users\Actions\RegisterUser;
use App\Domain\Users\Consents\GivenConsents;
use App\Domain\Users\DeviceInfo;
use App\Domain\Users\Email\AccountEmail;
use App\Domain\Users\Gender\AccountGender;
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
        private SignInNonces $nonces,
    ) {}

    /**
     * @param  array<string, mixed>  $credentials
     * @param  GivenConsents  $consents  souhlasy a texty obrazovky registrace; posuzují se jen při registraci
     * @param  string|null  $emailProof  doklad o ověření e-mailu (`/auth/email/confirm`); posuzuje se jen při registraci
     *
     * @throws SignInRejected
     */
    public function enter(string $method, array $credentials, SignInOrigin $origin, DeviceInfo $device, GivenConsents $consents, ?string $name = null, ?AccountGender $gender = null, ?string $email = null, ?string $emailProof = null): SignInResult
    {
        $signInMethod = $this->methods->get($method);

        // Transakce až kolem přihlášení: odmítnutý pokus (špatný kód) musí zůstat zapsaný.
        return $this->onceMore(fn (): SignInResult => $signInMethod->verify(
            $credentials,
            $origin,
            fn (string $identifier): SignInResult => Transaction::run(fn (): SignInResult => $this->signIn($signInMethod, $identifier, $device, $consents, $name, $gender, $email, $emailProof)),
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
                VerifiedIdentity::write($signInMethod->name(), $identifier, fn () => $this->succeeded(
                    $this->actions->run(Actor::user($userId), new AddVerifiedIdentity($signInMethod->name(), $identifier)),
                ));
            }
        });
    }

    /** @throws SignInRejected */
    private function signIn(SignInMethod $method, string $identifier, DeviceInfo $device, GivenConsents $consents, ?string $name, ?AccountGender $gender, ?string $email, ?string $emailProof): SignInResult
    {
        $existing = $this->find($method, $identifier);
        $userId = $existing ?? (string) Str::uuid7();

        return UserContext::run($userId, function () use ($existing, $userId, $method, $identifier, $device, $consents, $name, $gender, $email, $emailProof) {
            if ($existing === null) {
                $this->register($userId, $method, $identifier, $consents, $name, $gender, $email, $emailProof);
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
    private function register(string $userId, SignInMethod $method, string $identifier, GivenConsents $consents, ?string $name, ?AccountGender $gender, ?string $email, ?string $emailProof): void
    {
        // Neplatný e-mail má přednost před souhlasy: aplikace ho pošle ještě před jejich obrazovkou (#210).
        $email = $email === null ? null : AccountEmail::normalize($email);
        $create = fn () => $this->createAccount($userId, $method, $identifier, $consents, $name, $gender, $email);
        // Povinnost dokladu zapíná konfigurace (zakladatel 22. 12. 2026: „Postavit hned, zapnout s #490“). Neověřený
        // e-mail se odmítne také před souhlasy. Doklad se spotřebuje, jen když účet vznikne.
        if ($email !== null && $method->registrationNeedsEmail() && SignInSettings::flag('email_proof_required')) {
            $this->nonces->consume($emailProof ?? '', $create, $email, SignInRejected::emailUnverified());

            return;
        }
        $create();
    }

    /** @throws SignInRejected */
    private function createAccount(string $userId, SignInMethod $method, string $identifier, GivenConsents $consents, ?string $name, ?AccountGender $gender, ?string $email): void
    {
        $kind = $method->name();
        VerifiedIdentity::write($kind, $identifier, fn () => $this->succeeded(
            $this->actions->run(Actor::user($userId), new RegisterUser($kind, $identifier, $consents, $name, $gender, $email)),
        ));
        // Rod je v registraci povinný (zakladatel 14. 11. 2026, #1062). Až po souhlasech: komu chybí obojí,
        // dostane `consents_required`. Odmítnutí vrátí celou transakci, kód z SMS platí dál.
        if ($gender === null) {
            throw SignInRejected::genderRequired();
        }
        // Totéž platí pro e-mail u způsobů, které ho žádají (#210).
        if ($email === null && $method->registrationNeedsEmail()) {
            throw SignInRejected::emailRequired();
        }

        // Firma, členství a role jsou data firmy: zapisuje je akce firmy za nového vlastníka.
        // Zástupný název a slug do hotového onboardingu (#75), který název dodá (rozhodnutí v #13).
        $companyId = (string) Str::uuid7();
        $owner = Actor::onBehalfOfTradesman($companyId, $userId);
        $this->succeeded($this->actions->run($owner, new CreateCompany(
            SignInSettings::text('company.slug_prefix').Str::lower(Str::random(12)), SignInSettings::text('company.placeholder_name'),
        )));
        $membership = $this->succeeded($this->actions->run($owner, new AddMember($userId, MembershipRole::Owner->value)));
        $membershipId = $membership->data['membership_id'] ?? null;
        $this->succeeded($this->actions->run($owner, new AcceptMembership(is_string($membershipId) ? $membershipId : '')));
        // Předplatné vzniká s firmou (#317); tarif a období vybírá modul předplatného.
        $this->succeeded($this->actions->run($owner, StartSubscription::forNewCompany()));
        // Výchozí dohody vznikají s firmou (#1791); které to jsou, vybírá modul dohod.
        foreach (app(DefaultAgreements::class)->forNewCompany() as $agreement) {
            $this->succeeded($this->actions->run($owner, $agreement));
        }

        // Místní zástupce Seznámení (#570, #75), až nad hotovou firmou a členstvím a v transakci
        // registrace: selhání vrátí celou registraci. Skutečná registrace ukázku ani nesestaví.
        if (DemoGuard::allows()) {
            app(DemoAccount::class)->prepare($companyId, $userId);
        }
    }

    /** @throws SignInRejected */
    private function succeeded(Result $result): Result
    {
        return $result->ok() ? $result : throw SignInRejected::fromResult($result);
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
