<?php

namespace Tests\Support\Contacts;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Contacts\Actions\SetContactPrivacy;
use App\Domain\Contacts\Actions\SyncContacts;
use App\Domain\Contacts\ContactKeys;
use App\Domain\Contacts\Contacts;
use App\Domain\Rooms\IncomingMessage;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Rooms;

/**
 * Ruční označení soukromého čísla po vypnutí přístupu ke kontaktům (#1634, zakladatel 20. 12. 2026: „Smazat jen otisky
 * z telefonu (Doporučeno)“): otisky z telefonu zmizí, označení zůstane a dál působí. Volající nastaví `contacts.master_secret`.
 */
final class ManualPrivateMarks
{
    /** Číslo je jen v kontaktech telefonu člena (první synchronizace), člen ho nijak neoznačil. Vrátí otisk. */
    public static function inContacts(string $company, string $user, string $number): string
    {
        $hash = CompanyContext::run($company, fn () => app(ContactKeys::class)->hash($user, $number));
        ContactQuestions::grantAccess($company, $user);
        UserContext::run($user, fn () => app(Actions::class)->run(Actor::tradesman($company, $user), new SyncContacts('all', [$hash], [], 0)));

        return $hash;
    }

    /** Číslo je v kontaktech telefonu člena (otisk) a člen ho sám označil jako soukromé. */
    public static function mark(string $company, string $user, string $number): void
    {
        $hash = self::inContacts($company, $user, $number);
        UserContext::run($user, fn () => app(Actions::class)->run(Actor::tradesman($company, $user), new SetContactPrivacy($hash, true)));
    }

    /** @return array{hashes: int, marks: int} otisky z telefonu a ruční označení člena */
    public static function left(string $company, string $user): array
    {
        return CompanyContext::run($company, fn () => UserContext::run($user, fn () => [
            'hashes' => Contacts::hashes($user)->count(),
            'marks' => Contacts::privacy($user)->count(),
        ]));
    }

    /** Filtr, který zprávu z čísla vyřadil (`private_contact`), nebo `null`, když se uložila. */
    public static function screenedBy(string $company, string $number): ?string
    {
        $message = new IncomingMessage('sms', 'vonage', (string) Str::uuid7(), 'Ahoj, přijedeš v neděli?', senderAddress: $number);

        return Rooms::receive(Companies::find($company), $message)->excludedBy;
    }
}
