<?php

namespace App\Domain\Company\Profile;

use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;

/** Údaje pro veřejnou výlohu dostupné pod slugem firmy. */
final readonly class PublicStorefront
{
    public function __construct(
        public string $companyId,
        public string $name,
        public ?string $trade,
        public ?string $region,
    ) {}

    public static function find(string $slug): ?self
    {
        $companyId = self::companyId($slug);
        if ($companyId === null) {
            return null;
        }

        return CompanyContext::run($companyId, function () use ($companyId): ?self {
            $company = Company::query()->find($companyId);

            return $company === null ? null : self::of($company);
        });
    }

    /** Údaje výlohy už načtené firmy; volá se v `CompanyContext::run` této firmy. */
    public static function of(Company $company): self
    {
        $profile = TradesmanProfile::of($company);

        return new self($company->id, TradesmanProfile::ownerName($company->id) ?? $company->name, $profile->trade, $profile->region);
    }

    public static function companyId(string $slug): ?string
    {
        $id = DB::scalar('select public.storefront_company_id(?)', [$slug]);

        return is_string($id) ? $id : null;
    }
}
