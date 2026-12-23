<?php

namespace App\Domain\Contacts\Classification;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Membership;
use App\Domain\Contacts\Actions\ResolveContactConflict;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Domain\People\Identifiers\IdentifierTypes;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\People\Person;
use App\Domain\People\PersonLookup;
use App\Domain\People\Roles\PersonRole;
use App\Support\Registry\NamedRegistry;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use LogicException;

/**
 * Rozlišení příchozího čísla: soukromé, pracovní, nevím (#236). O číslo se starají kontakty a označení všech aktivních
 * členů firmy: soukromé je, když je soukromé u kteréhokoli z nich (rozhodl orchestrátor 23. 12. 2026; číslo parťáka patří
 * firmě, ne členovi). Které číslo je soukromé, říká jen {@see self::isPrivate()}. Pravidla jsou moduly, které se vzájemně
 * vylučují, takže na pořadí registrace nezáleží.
 *
 * @extends NamedRegistry<ClassificationRule>
 *
 * @phpstan-import-type ContactFacts from ClassificationRule
 */
final class ContactClassifier extends NamedRegistry
{
    /** Člen bez přístupu ke kontaktům i bez ručních označení: o čísle nic neví. */
    private const array NOTHING = ['marked' => false, 'in_contacts' => false, 'incomplete' => true, 'answer' => null, 'asked' => false];

    /**
     * Serverový šev pro #237: v kontextu firmy, bez uživatelského kontextu. Hash čísla se spočítá vždy klíčem člena
     * a porovná jen s jeho hashi. Jednorázovou otázku nabídne přes `Actions::run` členovi, který zákazníka označil.
     *
     * `ask` je člen, kterého se má Bára zeptat, jestli je číslo zákazník: má ho jen v kontaktech telefonu, firma u něj
     * nikoho nevede a nikdo ho neoznačil (zakladatel 23. 12. 2026). Z víc takových ten s nejstarším
     * členstvím. `number` je číslo v E.164.
     *
     * Volá ho filtr odesílatelů `private_contact` (#237).
     *
     * @return array{classification: string, questions: list<array{user_id: string, person_id: string}>, ask: string|null, number: string}
     *
     * @throws InvalidIdentifier
     */
    public function resolve(string $phone): array
    {
        if (UserContext::current() !== null) {
            throw new LogicException('Serverové rozlišení kontaktu vyžaduje kontext firmy bez uživatele.');
        }
        Contacts::lock();
        $number = app(IdentifierTypes::class)->identify('phone', $phone)->value;
        $person = app(PersonLookup::class)->byIdentifier('phone', $number);
        $customer = $person?->roles()->where('role', PersonRole::Customer)->exists() ?? false;
        // Telefon, který o sobě zákazník uvedl a nikdo ho neověřil, člověka nepáruje, ale zpráva z něj se zahodit nesmí.
        $known = $person !== null || Person::query()->where('unverified_contacts->phone', $number)->exists();
        $members = [];
        foreach (self::activeMembers() as $userId) {
            $members[$userId] = UserContext::run($userId, fn () => $this->read($userId, $number, $person));
        }
        $facts = [
            'private' => array_any($members, fn (array $member): bool => self::isPrivate($member, $known, $customer)),
            // Zákazník, kterého člen označil jako soukromého, čeká na jeho odpověď.
            'unresolved' => $customer && array_any($members, fn (array $member): bool => $member['marked'] && $member['answer'] === null),
            'known' => $known,
            'incomplete' => $members === [] || array_any($members, fn (array $member): bool => $member['incomplete']),
        ];
        $marked = array_any($members, fn (array $member): bool => $member['marked']);

        return [
            'classification' => $this->rule($facts)->name(),
            'questions' => $person !== null && $customer ? $this->offerQuestions($members, $person) : [],
            'ask' => $facts['private'] && ! $marked ? array_find_key($members, fn (array $member): bool => $member['in_contacts']) : null,
            'number' => $number,
        ];
    }

    /**
     * Uživatelé aktivních členů od nejstaršího členství.
     *
     * @return list<string>
     */
    private static function activeMembers(): array
    {
        /** @var list<string> $userIds */
        $userIds = Membership::query()->whereIn('user_id', Membership::activeUserIds())->orderBy('created_at')->orderBy('id')->pluck('user_id')->all();

        return $userIds;
    }

    /**
     * Jednorázová otázka každému členovi, který zákazníka označil jako soukromého a ještě ji nedostal.
     *
     * @param  array<string, array{marked: bool, in_contacts: bool, incomplete: bool, answer: bool|null, asked: bool}>  $members
     * @return list<array{user_id: string, person_id: string}>
     */
    private function offerQuestions(array $members, Person $customer): array
    {
        $questions = [];
        foreach ($members as $userId => $member) {
            if (! $member['marked'] || $member['asked']) {
                continue;
            }
            $result = app(Actions::class)->run(Actor::system(CompanyContext::active()), new ResolveContactConflict($userId, $customer->id));
            if (($result->data['asked'] ?? false) === true) {
                $questions[] = ['user_id' => $userId, 'person_id' => $customer->id];
            }
        }

        return $questions;
    }

    /**
     * Jediná definice soukromého čísla: člen ho sám označil, nebo ho má v kontaktech telefonu a firma u něj nikoho
     * nevede (slib v Účtu, #238; zakladatel 22. 12. 2026: „Nesloučit, nejdřív opravit server (Doporučeno)“). Vede ho
     * i s neověřeným telefonem z výlohy. Číslo člověka ze Šuplíku přítomnost v kontaktech soukromým nedělá (vize v4, 3.1);
     * u zákazníka, kterého člen označil, rozhodne jeho odpověď na otázku.
     *
     * @param  array{marked: bool, in_contacts: bool, incomplete: bool, answer: bool|null, asked: bool}  $member
     */
    private static function isPrivate(array $member, bool $known, bool $customer): bool
    {
        return $member['marked']
            ? ! $customer || $member['answer'] === false
            : $member['in_contacts'] && ! $known;
    }

    /**
     * Bez přístupu ke kontaktům nejsou otisky z telefonu, ale ruční označení soukromých čísel a odpovědi na otázky
     * platí dál: řekl je člen sám (zakladatel 20. 12. 2026, #1634).
     *
     * @return array{marked: bool, in_contacts: bool, incomplete: bool, answer: bool|null, asked: bool}
     */
    private function read(string $userId, string $number, ?Person $person): array
    {
        $access = app(Contacts::class)->ownState()['access'];
        // Bez přístupu i bez označení není s čím porovnat a klíč (hlavní tajemství) se neodvozuje.
        if ($access === 'none' && ! Contacts::privacy($userId)->exists()) {
            return self::NOTHING;
        }
        $hash = app(ContactKeys::class)->hash($userId, $number);
        /** @var object{use_for_work: bool|null}|null $question */
        $question = $person === null ? null : Contacts::questions($userId)->where('person_id', $person->id)->first();

        return [
            'marked' => Contacts::privacy($userId)->where('hmac', $hash)->exists(),
            'in_contacts' => Contacts::hashes($userId)->where('hmac', $hash)->exists(),
            'incomplete' => $access !== 'all',
            'answer' => $question?->use_for_work,
            'asked' => $question !== null,
        ];
    }

    /** @param ContactFacts $facts */
    private function rule(array $facts): ClassificationRule
    {
        $accepting = array_values(array_filter($this->all(), fn (ClassificationRule $rule) => $rule->accepts($facts)));
        if (count($accepting) !== 1) {
            throw new LogicException('Pravidla rozlišení kontaktu se musí vzájemně vylučovat a pokrýt každý případ.');
        }

        return $accepting[0];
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
