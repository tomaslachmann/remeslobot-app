<?php

namespace App\Domain\Contacts;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\InvocationInput;
use App\Domain\Company\Membership;
use App\Domain\Contacts\Actions\ResolveContactConflict;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Contacts\Classification\ClassificationRule;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\PersonLookup;
use App\Domain\People\Roles\PersonRole;
use App\Support\Database\TransactionLock;
use App\Support\Registry\NamedRegistry;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Hranice kontaktů: žádný seznam hashů ani klíč kolegy nesmí do aplikace. */
/** @extends NamedRegistry<ClassificationRule> */
final class Contacts extends NamedRegistry
{
    public static function lock(): void
    {
        // Sync, odebrání přístupu a výmaz člověka mají stejné pořadí zápisů.
        TransactionLock::acquire('contacts', CompanyContext::active());
    }

    public static function memberId(): string
    {
        $userId = UserContext::active();
        if (Membership::activeFor($userId) === null) {
            throw new NotFoundHttpException;
        }

        return $userId;
    }

    public function ownKey(): string
    {
        return bin2hex(app(ContactKeys::class)->forUser(self::memberId()));
    }

    /** @return array{access: string, version: int} */
    public function ownState(): array
    {
        /** @var object{access: string, version: int}|null $row */
        $row = self::state(self::memberId())->first();

        return ['access' => $row->access ?? 'none', 'version' => $row->version ?? 0];
    }

    /** @internal Dotazy vždy pod firemní i uživatelskou RLS. */
    public static function hashes(string $userId): Builder
    {
        return DB::table('contact_hashes')->where('company_id', CompanyContext::active())->where('user_id', $userId);
    }

    /** @internal */
    public static function state(string $userId): Builder
    {
        return DB::table('contact_syncs')->where('company_id', CompanyContext::active())->where('user_id', $userId);
    }

    /** Plošně pro člena: historický delta batch může nést i už odebraný hash. */
    public static function forgetSyncInputs(ActionContext $context, string $userId): void
    {
        InvocationInput::clearForActor($context, SyncContacts::class, $userId);
        InvocationInput::clearForActor($context, SetContactPrivacy::class, $userId);
    }

    /** @internal */
    public static function privacy(string $userId): Builder
    {
        return DB::table('contact_privacy')->where('company_id', CompanyContext::active())->where('user_id', $userId);
    }

    /** @internal */
    public static function questions(string $userId): Builder
    {
        return DB::table('contact_questions')->where('company_id', CompanyContext::active())->where('user_id', $userId);
    }

    /**
     * Serverový šev #237: ve firemním kontextu, bez uživatelského kontextu.
     * Porovnání proběhne pro každého člena zvlášť, žádné sdílení hashů mezi uživateli.
     * Nabídnutí jednorázové otázky jde přes Actions::run; nic z hovoru ani zprávy se neukládá.
     *
     * @return array{classification: string, questions: list<array{user_id: string, person_id: string}>}
     *
     * @throws InvalidIdentifier
     */
    public function resolve(string $phone): array
    {
        if (UserContext::current() !== null) {
            throw new LogicException('Serverové rozlišení kontaktu vyžaduje kontext firmy bez uživatele.');
        }
        self::lock();
        $number = app(IdentifierTypes::class)->identify('phone', $phone)->value;
        $person = app(PersonLookup::class)->byIdentifier('phone', $number);
        $customer = $person?->roles()->where('role', PersonRole::Customer)->exists() ?? false;
        $members = Membership::activeUserIds();
        $facts = ['private' => false, 'unresolved' => false, 'known' => $person !== null, 'incomplete' => $members === []];
        $questions = [];
        foreach ($members as $userId) {
            $read = UserContext::run($userId, function () use ($userId, $number, $person): array {
                $access = app(self::class)->ownState()['access'];
                if ($access === 'none') {
                    return ['private' => false, 'in_contacts' => false, 'incomplete' => true, 'answer' => null, 'asked' => false];
                }
                $hash = hash_hmac('sha256', $number, app(ContactKeys::class)->forUser($userId));
                /** @var object{use_for_work: bool|null}|null $question */
                $question = self::questions($userId)->where('person_id', $person?->id)->first();

                return [
                    'in_contacts' => self::hashes($userId)->where('hmac', $hash)->exists(),
                    'asked' => $question !== null,
                    'private' => self::privacy($userId)->where('hmac', $hash)->exists(),
                    'incomplete' => $access !== 'all',
                    'answer' => $question?->use_for_work,
                ];
            });
            $facts['incomplete'] = $facts['incomplete'] || $read['incomplete'];
            if (! $read['private']) {
                $facts['unresolved'] = $facts['unresolved'] || ($read['in_contacts'] && $person === null);

                continue;
            }
            $facts['private'] = $facts['private'] || ! $customer || $read['answer'] === false;
            $facts['unresolved'] = $facts['unresolved'] || ($customer && $read['answer'] === null);
            if ($customer && ! $read['asked']) {
                $result = app(Actions::class)->run(Actor::system(CompanyContext::active()), new ResolveContactConflict($userId, $person->id));
                if (($result->data['asked'] ?? false) === true) {
                    $questions[] = ['user_id' => $userId, 'person_id' => $person->id];
                }
            }
        }
        foreach ($this->all() as $rule) {
            if ($rule->accepts($facts)) {
                return ['classification' => $rule->name(), 'questions' => $questions];
            }
        }
        throw new LogicException('Registr rozlišení kontaktů není úplný.');
    }

    /** @return list<array{person_id: string}> */
    public function pendingQuestions(): array
    {
        /** @var list<array{person_id: string}> $questions */
        $questions = self::questions(self::memberId())->whereNull('use_for_work')->orderBy('id')
            ->get(['person_id'])->map(function (object $row): array {
                /** @var string $personId */
                $personId = $row->person_id;

                return ['person_id' => (string) $personId];
            })->all();

        return $questions;
    }

    protected function kind(): string
    {
        return 'Rozlišení kontaktu';
    }

    protected function type(): string
    {
        return ClassificationRule::class;
    }
}
