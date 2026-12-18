<?php

namespace App\Http\Resources\Company;

use App\Domain\Calendar\WorkingWeek;
use App\Domain\Company\Settings\MemberSettingsSnapshot;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Nastavení firmy a přihlášeného člena (#1648). Týden je seznam dnů (`day` je ISO den, 1 = pondělí) s úseky
 * `from`–`to` v místním čase firmy (`timezone`); den bez úseků v seznamu není a prázdný seznam je týden bez pracovní doby.
 * `working_hours.company` je týden firmy, `member` vlastní týden člena (`null`, dokud ho nemá) a `effective` ten, podle
 * kterého se členovi nabízí čas. `home_base` je výchozí místo jen přihlášeného člena (adresa, jak ji řekl), `null`,
 * dokud ho neřekl; souřadnice se nevrací. `address` je oslovení člena (`informal` tyká, `formal` vyká, #1646); `salutation` je oslovení v rozhovoru, jak ho člen řekl, `null`, dokud ho neřekl (#1651).
 *
 * @property MemberSettingsSnapshot $resource
 *
 * @phpstan-type Week list<array{day: int, ranges: list<array{from: string, to: string}>}>
 */
final class MemberSettingsResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array{trade: string|null, region: string|null, timezone: string, working_hours: array{company: Week, member: Week|null, effective: Week}, home_base: array{address: string}|null, address: string, salutation: string|null}
     */
    public function toArray(Request $request): array
    {
        $settings = $this->resource;

        return [
            'trade' => $settings->trade,
            'region' => $settings->region,
            'timezone' => $settings->timezone,
            'working_hours' => [
                'company' => self::days($settings->companyWeek),
                'member' => $settings->memberWeek === null ? null : self::days($settings->memberWeek),
                'effective' => self::days($settings->effectiveWeek()),
            ],
            'home_base' => $settings->homeBase === null ? null : ['address' => $settings->homeBase->address],
            'address' => $settings->address->value,
            'salutation' => $settings->salutation,
        ];
    }

    /** @return list<array{day: int, ranges: list<array{from: string, to: string}>}> */
    private static function days(WorkingWeek $week): array
    {
        $days = [];
        foreach ($week->toArray() as $day => $ranges) {
            $items = [];
            foreach ($ranges as [$from, $to]) {
                $items[] = ['from' => (string) $from, 'to' => (string) $to];
            }
            $days[] = ['day' => (int) $day, 'ranges' => $items];
        }

        return $days;
    }
}
