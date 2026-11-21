<?php

namespace App\Domain\Company\Profile;

use App\Domain\Company\Company;
use App\Domain\Company\Principal\Principal;
use App\Domain\Users\Gender\AccountGender;
use App\Models\User;
use Illuminate\Support\Str;

/**
 * Co parťák o řemeslníkovi ví (#571): obor a region jsou údaje firmy, jméno je účtu, který
 * s parťákem mluví. Tah pro zákazníka žádný účet nemá, zná jméno vlastníka ({@see self::ownerName()}).
 * Chybějící údaj je `null`.
 */
final readonly class TradesmanProfile
{
    /** Délka sloupců `companies.trade` a `companies.region`. */
    public const int MAX_LENGTH = 255;

    public function __construct(
        public ?string $trade,
        public ?string $region,
    ) {}

    public static function of(Company $company): self
    {
        return new self(self::clean($company->trade), self::clean($company->region));
    }

    /**
     * Jméno účtu. Čte ve firmě z `CompanyContext::run()`: politika `user_company_select` pustí jen
     * člena s přijatým členstvím v téže firmě, jinak je výsledek `null`.
     */
    public static function accountName(string $userId): ?string
    {
        return array_values(self::accountNames([$userId]))[0] ?? null;
    }

    /**
     * Jména účtů naráz: ID uživatele => jméno. Kdo jméno nemá nebo ho politika nepustí (viz
     * {@see self::accountName()}), v seznamu chybí.
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public static function accountNames(array $userIds): array
    {
        $names = [];
        // Stačí jméno.
        foreach (User::query()->whereKey($userIds)->pluck('name', 'id') as $userId => $name) {
            $clean = self::clean(is_string($name) ? $name : null);
            if ($clean !== null) {
                $names[(string) $userId] = $clean;
            }
        }

        return $names;
    }

    /**
     * Jméno a rod účtu jedním čtením (jinak viz {@see self::accountName()}, {@see self::accountGenders()}).
     * Chybějící údaj je `null`.
     *
     * @return array{0: string|null, 1: AccountGender|null}
     */
    public static function accountNameAndGender(string $userId): array
    {
        $user = User::query()->whereKey($userId)->first(['id', 'name', 'gender']);

        return [self::clean($user?->name), $user?->gender];
    }

    /**
     * Rody účtů naráz: ID uživatele => rod. Kdo rod nemá nebo ho politika nepustí (viz
     * {@see self::accountName()}), v seznamu chybí; mluví se o něm jako dosud.
     *
     * @param  list<string>  $userIds
     * @return array<string, AccountGender>
     */
    public static function accountGenders(array $userIds): array
    {
        return array_filter(User::query()->whereKey($userIds)->get(['id', 'gender'])->mapWithKeys(fn (User $user): array => [$user->id => $user->gender])->all());
    }

    /** Jméno zastupovaného člena firmy, v pilotu vlastníka ({@see Principal::memberId()}). Čte ve firmě z `CompanyContext::run()`. */
    public static function ownerName(string $companyId): ?string
    {
        $owner = Principal::memberId($companyId);

        return $owner === null ? null : self::accountName($owner);
    }

    /**
     * Údaj na jeden řádek bez okrajových mezer, řídicích a neviditelných znaků; prázdný je `null`.
     * Celé `\p{Mn}` ne: rozložená diakritika („Pe\u{0301}tr“) musí zůstat, proto jen selektory variant.
     */
    public static function clean(?string $value): ?string
    {
        $clean = Str::squish((string) preg_replace('/[\p{Cc}\p{Cf}\p{Cn}\p{Co}\x{FE00}-\x{FE0F}\x{E0100}-\x{E01EF}]/u', '', Str::squish($value ?? '')));

        return $clean === '' ? null : $clean;
    }
}
