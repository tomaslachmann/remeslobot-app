<?php

namespace App\Domain\Exports\Parts\CompanyProfile;

use App\Domain\Actions\Actor;
use App\Domain\BusinessRegister\EconomicActivity;
use App\Domain\Calendar\CalendarMemberWorkingHours;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\Parts\ExportPart;
use App\Domain\Exports\Parts\RecordsFile;
use App\Support\Time\Timezone;
use Illuminate\Database\Eloquent\Collection;

/**
 * Údaje samotné firmy (#1622), `company.json`: fakturační údaje, bankovní účty, obor, pracovní doba a aktivní členové.
 * Pole s jediným záznamem, aby měl soubor stejný tvar jako ostatní. Provozní stav firmy (úsporný režim, tarif) tu není.
 */
final readonly class CompanyProfilePart implements ExportPart
{
    public function name(): string
    {
        return 'company_profile';
    }

    public function title(): string
    {
        return 'Údaje firmy';
    }

    public function write(Actor $system, ExportArchive $archive): void
    {
        $archive->addText('company.json', (new RecordsFile($system))->add(
            fn () => Company::query(),
            fn (Collection $companies, Timezone $timezone): array => array_values($companies->map(fn (Company $company) => self::record($company, $timezone))->all()),
        )->json());
    }

    /** @return array<string, mixed> */
    private static function record(Company $company, Timezone $timezone): array
    {
        $calendar = CalendarSettings::query()->first();

        return [
            'address' => RecordsFile::address('companies', $company->id),
            'name' => $company->name,
            'ico' => $company->ico,
            'dic' => $company->dic,
            'vat_payer' => $company->vat_payer,
            // Neplátce základ ceny nemá, stejně jako v `price_list.json`.
            'price_basis' => $company->vat_payer ? $company->price_basis : null,
            'legal_form' => $company->legal_form_name,
            'registry_entry' => $company->registry_entry,
            'registered_address' => [
                'street' => $company->address_street,
                'building_number' => $company->address_building_number,
                'city' => $company->address_city,
                'postal_code' => $company->address_postal_code,
                'country' => $company->address_country,
            ],
            'economic_activities' => array_map(fn (EconomicActivity $activity) => $activity->toArray(), $company->economic_activities ?? []),
            'trade' => $company->trade,
            'region' => $company->region,
            'phone_region' => $company->phone_region,
            'timezone' => $timezone->name,
            'bank_accounts' => array_values(BankAccount::listed()->map(fn (BankAccount $account) => $account->described())->all()),
            'working_hours' => self::week($calendar?->working_hours),
            'survey_minutes' => $calendar?->survey_minutes,
            'members' => self::members(),
        ];
    }

    /** @return list<array<string, mixed>> aktivní členové od nejstaršího členství */
    private static function members(): array
    {
        $members = Membership::query()->whereIn('user_id', Membership::activeUserIds())->orderBy('id')->get();
        $names = TradesmanProfile::accountNames(array_values($members->map(fn (Membership $member) => $member->user_id)->all()));
        $hours = CalendarMemberWorkingHours::query()->get()->keyBy('membership_id');

        return array_values($members->map(fn (Membership $member) => [
            'name' => $names[$member->user_id] ?? null,
            'home_base' => $member->homeBase()?->address,
            'working_hours' => self::week($hours->get($member->id)?->working_hours),
        ])->all());
    }

    /**
     * Týden jako objekt ISO den => úseky i tehdy, když je prázdný; nenastavený je `null`.
     *
     * @param  array<mixed>|null  $week
     */
    private static function week(?array $week): ?object
    {
        return $week === null ? null : (object) $week;
    }
}
