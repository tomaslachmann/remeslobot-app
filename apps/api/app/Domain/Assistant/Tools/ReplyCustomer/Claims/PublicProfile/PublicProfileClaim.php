<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\PublicProfile;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;
use App\Domain\Company\Company;
use App\Domain\Company\Profile\TradesmanProfile;

/**
 * Tvrzení `public_profile` (#624): odpověď se opírá o jméno řemeslníka, obor nebo region z profilu
 * řemeslníka, ne ze scénáře. Zakladatel 6. 11. 2026: „Veřejná vizitka + vlastní nástroje
 * (Recommended)“ a 7. 11. 2026: „Jméno ze vzájemného kontextu (Recommended)“: jméno je totéž, které
 * Bára vidí v místnosti ({@see TradesmanProfile::ownerName()}).
 *
 * Model vybírá jen údaj, hodnota je z databáze firmy tahu. Je to opora pro kontrolu, ne věta z kódu:
 * Bára to řekne vlastními slovy, proto nemá frázi. Údaj, který firma nemá, oporu nedá.
 *
 * TODO(#636): kontrola hledá jen chybějící oporu, ne rozpor s tvrzením; rozhodne měření.
 * TODO(#596): přiřazený člověk místo vlastníka vyžaduje změnu vstupu `support`.
 */
final readonly class PublicProfileClaim implements ClaimKind, Free
{
    public const string NAME = 'public_profile';

    private const string TRADESMAN_NAME = 'tradesman_name';

    private const string TRADE = 'trade';

    private const string REGION = 'region';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            'field' => [
                'type' => 'string',
                'enum' => [self::TRADESMAN_NAME, self::TRADE, self::REGION],
                'description' => 'Který údaj o řemeslníkovi odpověď říká: jméno, obor, nebo region. V textu to řekni vlastními slovy.',
            ],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $field = $claim['field'] ?? null;
        $value = is_string($field) ? (self::profile()[$field] ?? null) : null;

        return $value === null ? null : ['field' => $field, 'value' => $value];
    }

    /** Odpověď, která nic nového neslibuje, odejde sama (zakladatel 7. 11. 2026: „Bez ceny a termínu sama (Recommended)“). */
    public function riskType(): string
    {
        return self::class;
    }

    /** Údaj, který firma nemá, Bára dostane jako chybu a odpoví bez něj dalším pokusem (#624). */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        return null;
    }

    /** @return array<string, string|null> údaje firmy, pro kterou tvrzení právě běží; chybějící je `null` */
    private static function profile(): array
    {
        $company = Company::current();
        $profile = TradesmanProfile::of($company);

        return [
            self::TRADESMAN_NAME => TradesmanProfile::ownerName($company->id),
            self::TRADE => $profile->trade,
            self::REGION => $profile->region,
        ];
    }
}
