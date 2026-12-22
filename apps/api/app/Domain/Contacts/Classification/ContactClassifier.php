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
 * Rozlišení příchozího čísla: soukromé, pracovní, nevím (#236). Rozhoduje jen člen, kterému
 * číslo patří (číslo, na které zákazník volá nebo píše); kontakty ostatních členů výsledek
 * neovlivní (zakladatel 21. 11. 2026: „Jen vlastník čísla (Recommended)“). Které číslo je soukromé,
 * říká jen {@see self::isPrivate()}. Pravidla jsou moduly, které se vzájemně vylučují, takže na pořadí
 * registrace nezáleží.
 *
 * @extends NamedRegistry<ClassificationRule>
 *
 * @phpstan-import-type ContactFacts from ClassificationRule
 */
final class ContactClassifier extends NamedRegistry
{
    /** Člen bez aktivního členství, nebo bez přístupu ke kontaktům i bez ručních označení: o čísle nic neví. */
    private const array NOTHING = ['marked' => false, 'in_contacts' => false, 'incomplete' => true, 'answer' => null, 'asked' => false];

    /**
     * Serverový šev pro #237: v kontextu firmy, bez uživatelského kontextu. Hash čísla se spočítá
     * jen klíčem vlastníka a porovná jen s jeho hashi. Jednorázovou otázku nabídne přes
     * `Actions::run`; obsah hovoru ani zprávy se neukládá.
     *
     * Volá ho filtr odesílatelů `private_contact` (#237). Vlastníka čísla dodá adaptér kanálu
     * v `IncomingMessage::$recipientUserId`.
     *
     * @return array{classification: string, questions: list<array{user_id: string, person_id: string}>}
     *
     * @throws InvalidIdentifier
     */
    public function resolve(string $phone, string $ownerUserId): array
    {
        if (UserContext::current() !== null) {
            throw new LogicException('Serverové rozlišení kontaktu vyžaduje kontext firmy bez uživatele.');
        }
        Contacts::lock();
        $number = app(IdentifierTypes::class)->identify('phone', $phone)->value;
        $person = app(PersonLookup::class)->byIdentifier('phone', $number);
        $customer = $person?->roles()->where('role', PersonRole::Customer)->exists() ?? false;
        $owner = self::NOTHING;
        if (Membership::activeFor($ownerUserId) !== null) {
            $owner = UserContext::run($ownerUserId, fn () => $this->read($ownerUserId, $number, $person));
        }
        $facts = [
            'private' => self::isPrivate($owner, known: $person !== null, customer: $customer),
            // Zákazník, kterého člen označil jako soukromého, čeká na jeho odpověď.
            'unresolved' => $owner['marked'] && $customer && $owner['answer'] === null,
            'known' => $person !== null,
            'incomplete' => $owner['incomplete'],
        ];
        $questions = [];
        if ($person !== null && $customer && $owner['marked'] && ! $owner['asked']) {
            $result = app(Actions::class)->run(Actor::system(CompanyContext::active()), new ResolveContactConflict($ownerUserId, $person->id));
            if (($result->data['asked'] ?? false) === true) {
                $questions[] = ['user_id' => $ownerUserId, 'person_id' => $person->id];
            }
        }

        return ['classification' => $this->rule($facts)->name(), 'questions' => $questions];
    }

    /**
     * Jediná definice soukromého čísla: člen ho sám označil, nebo ho má v kontaktech telefonu a firma u něj nikoho
     * nevede (slib v Účtu, #238; zakladatel 22. 12. 2026: „Nesloučit, nejdřív opravit server (Doporučeno)“). Číslo
     * člověka ze Šuplíku přítomnost v kontaktech soukromým nedělá (vize v4, 3.1); u zákazníka, kterého člen označil,
     * rozhodne jeho odpověď na otázku.
     *
     * @param  array{marked: bool, in_contacts: bool, incomplete: bool, answer: bool|null, asked: bool}  $owner
     */
    private static function isPrivate(array $owner, bool $known, bool $customer): bool
    {
        return $owner['marked']
            ? ! $customer || $owner['answer'] === false
            : $owner['in_contacts'] && ! $known;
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
