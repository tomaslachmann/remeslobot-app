<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Member;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\AcceptMembership;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\MembershipRole;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\Fixtures\Fixture;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Domain\Users\Actions\RecordAccountGender;
use App\Domain\Users\Actions\RegisterUser;
use App\Domain\Users\Gender\AccountGender;
use App\Domain\Users\SignIn\VerifiedIdentity;
use App\Support\Database\Transaction;
use App\Support\Tenancy\UserContext;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * `fixtures.member`: řemeslník firmy, se kterým parťák mluví v rozhovoru (#219). Zaregistruje se
 * stejnou akcí jako v aplikaci, se všemi povinnými souhlasy v aktuálním znění
 * ({@see CurrentConsents}), a stane se aktivním členem firmy běhu. Jeho ID je v seedu (`member.0`)
 * pro termíny a zprávy řemeslníka. Volitelný `gender` (`female`, `male`) zapíše rod účtu stejnou akcí
 * jako aplikace ({@see RecordAccountGender}, #992); bez něj účet rod nemá a nic se z jména nedomýšlí.
 *
 * Identita je vygenerovaná a jedinečná pro běh (běhy sdílí databázi evalu, telefon z případu
 * by se při opakování srazil s identitou předchozího běhu).
 *
 * ```yaml
 * member: {name: Petr Hájek, gender: male}
 * ```
 */
final readonly class MemberFixture implements Fixture
{
    /** Druh identity seedu: identifikátor jako `sub` poskytovatele, ne telefon. */
    private const string IDENTITY = 'apple';

    public function __construct(
        private Actions $actions,
        private CurrentConsents $consents,
    ) {}

    public function name(): string
    {
        return 'member';
    }

    public function opensConversation(): bool
    {
        return false;
    }

    public function prepare(mixed $config): Closure
    {
        $member = Shape::map($config, 'fixtures.member', ['name', 'gender']);
        $name = Shape::string($member['name'] ?? null, 'fixtures.member.name');
        $gender = isset($member['gender']) ? Shape::string($member['gender'], 'fixtures.member.gender') : null;
        if ($gender !== null && AccountGender::tryFrom($gender) === null) {
            throw new InvalidArgumentException('`fixtures.member.gender` má být '.implode(' nebo ', array_column(AccountGender::cases(), 'value')).' (je '.$gender.').');
        }

        return function (TurnWorld $world) use ($name, $gender): void {
            $userId = (string) Str::uuid7();
            $identifier = 'eval:'.$userId;
            Transaction::run(fn (): Result => UserContext::run($userId, fn (): Result => VerifiedIdentity::write(self::IDENTITY, $identifier, fn (): Result => self::ok(
                $this->actions->run(Actor::user($userId), new RegisterUser(self::IDENTITY, $identifier, $this->consents->given(), $name)),
            ))));
            if ($gender !== null) {
                $recorded = UserContext::run($userId, fn (): Result => self::ok($this->actions->run(Actor::user($userId), new RecordAccountGender($gender, $name))));
                if (($recorded->data['recorded'] ?? false) !== true) {
                    throw new RuntimeException('Rod z `fixtures.member.gender` se nezapsal.');
                }
            }
            $added = self::ok($this->actions->run(Actor::system($world->companyId), new AddMember($userId, MembershipRole::Owner->value)));
            $membershipId = $added->data['membership_id'] ?? null;
            UserContext::run($userId, fn (): Result => self::ok($this->actions->run(
                Actor::tradesman($world->companyId, $userId),
                new AcceptMembership(is_string($membershipId) ? $membershipId : ''),
            )));
            $world->seeds->add($this->name(), $userId);
        };
    }

    private static function ok(Result $result): Result
    {
        return $result->ok() ? $result : throw new RuntimeException("Řemeslníka z `fixtures.member` nešlo založit: {$result->reason}");
    }
}
