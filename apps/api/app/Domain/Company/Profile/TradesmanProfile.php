<?php

namespace App\Domain\Company\Profile;

use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\MembershipRole;
use App\Domain\Company\MembershipState;
use Illuminate\Support\Str;

/**
 * Co parťák o řemeslníkovi ví (#571): jméno vlastníka firmy, obor a region. Chybějící údaj je
 * `null`. Jméno je vždy vlastníka, ne přihlášeného uživatele: tah pro zákazníka žádného nemá
 * a text pro všechny tahy firmy tak zůstává stejný (cache prefixu). Víc vlastníků: nejstarší členství.
 */
final readonly class TradesmanProfile
{
    /** Délka sloupců `companies.trade` a `companies.region`. */
    public const int MAX_LENGTH = 255;

    public function __construct(
        public ?string $name,
        public ?string $trade,
        public ?string $region,
    ) {}

    /** Čte v `CompanyContext::run()` firmy: jméno jejího člena pustí politika `user_company_select`. */
    public static function of(Company $company): self
    {
        $owner = Membership::query()
            ->where('role', MembershipRole::Owner->value)
            ->where('state', MembershipState::Active->value)
            ->orderBy('created_at')->orderBy('id')
            ->first();
        // Jen sloupec: aplikační role smí z `users` číst jen vybrané sloupce.
        $name = $owner?->user()->value('name');

        return new self(self::clean(is_string($name) ? $name : null), self::clean($company->trade), self::clean($company->region));
    }

    /** Údaj na jeden řádek bez okrajových mezer; prázdný je `null`. */
    public static function clean(?string $value): ?string
    {
        $clean = Str::squish($value ?? '');

        return $clean === '' ? null : $clean;
    }
}
