<?php

namespace App\Domain\Exports\Messages;

use App\Domain\CustomerPortal\Messages\DerivedLinkTokens;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\People\Person;
use App\Domain\People\Roles\PersonRole;
use App\Domain\People\Roles\RoleAssignment;
use App\Domain\Rooms\Outbound\Links\MessageLink;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/**
 * Odkaz na balík pro účetní v e-mailu (#1626; zakladatel 23. 12. 2026: „Odkaz s omezenou platností (Doporučeno)“):
 * funguje bez přihlášení, jen na jeden balík a jen do konce jeho platnosti. Stejný vzor jako odkaz do portálu (ADR 0047):
 * zpráva nese ID exportu a zástupné místo, token je odvozený klíčem odkazů ({@see DerivedLinkTokens}), adresu složí až
 * odeslání a server drží jen otisk tokenu, který zapíše {@see SharePack}.
 */
final readonly class PackLink implements MessageLink
{
    public const string NAME = 'accountant_pack';

    /** Zástupné místo v textu šablony a uložené zprávy. */
    public const string PLACEHOLDER = '[odkaz na balík]';

    /**
     * Kolik dní balík platí: připravený od dokončení (zakladatel 25. 12. 2026: „14 dní (Doporučeno)“, #2431), poslaný
     * znovu od odeslání, a s ním odkaz (rozhodnutí orchestrátora 23. 12. 2026, zakladatel může změnit).
     */
    public const int VALID_DAYS = 14;

    /** Delší řetězec token není; neotiskuje se ani nehledá. */
    private const int MAX_TOKEN_LENGTH = 64;

    public function name(): string
    {
        return self::NAME;
    }

    public function placeholder(): string
    {
        return self::PLACEHOLDER;
    }

    /** Adresa jen pro balík, který jde stáhnout, a jen do místnosti člověka, který je pořád účetní; jinak `null`. */
    public function url(RoomMessage $message): ?string
    {
        $export = CompanyExport::query()->find($message->link_ref);
        $person = RoomCustomer::person($message->room_id);
        if ($export === null || $export->link_token_hash === null || ! self::available($export) || $person === null || ! self::accountant($person)) {
            return null;
        }
        foreach (DerivedLinkTokens::of($export->id) as $token) {
            if (hash_equals($export->link_token_hash, self::hash($token))) {
                return route('exports.shared', ['token' => $token]);
            }
        }

        return null;
    }

    /** Export k tokenu z adresy, i po konci platnosti; `null` pro neznámý token. Firmu najde jen úzká funkce podle otisku. */
    public function open(string $token): ?CompanyExport
    {
        if ($token === '' || strlen($token) > self::MAX_TOKEN_LENGTH) {
            return null;
        }
        $hash = self::hash($token);
        $companyId = DB::scalar('select public.find_company_id_by_export_token(?)', [$hash]);

        return is_string($companyId) ? CompanyContext::run($companyId, fn (): ?CompanyExport => CompanyExport::query()->where('link_token_hash', $hash)->first()) : null;
    }

    /** Otisk tokenu, který dnes odkaz na export `$exportId` dostane. */
    public static function hashOf(string $exportId): string
    {
        return self::hash(DerivedLinkTokens::current($exportId));
    }

    /** Je export hotový balík pro účetní, který jde ještě stáhnout? */
    public static function available(CompanyExport $export): bool
    {
        return $export->kind === ExportKinds::ACCOUNTANT && $export->state === CompanyExport::READY && ! $export->expired();
    }

    public static function accountant(Person $person): bool
    {
        return $person->roles->contains(fn (RoleAssignment $assignment): bool => $assignment->role === PersonRole::Accountant);
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
