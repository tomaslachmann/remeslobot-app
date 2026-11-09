<?php

namespace App\Http\Resources\Rooms;

use App\Domain\Jobs\Job;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * Zakázka, na kterou jde historii místnosti zúžit: ID pro filtr a název pro volbu. `site` je místo
 * realizace (#867): `address` je text, jak ho řekl zákazník nebo zapsal řemeslník, nikdy text od
 * poskytovatele geocodingu, a `verified` říká, jestli ho potvrdil návrh geocodingu. Chybí, dokud
 * zakázka místo nemá. Jen pro řemeslníka: zákazníkovi se tenhle tvar neposílá.
 *
 * @property Job $resource
 */
final class RoomJobResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, title: string, site: array{address: string, verified: bool}|MissingValue} */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource->id,
            'title' => $this->resource->title,
            /**
             * @var array{address: string, verified: bool}
             *
             * @optional
             */
            'site' => self::site($this->resource) ?? new MissingValue,
        ];
    }

    /**
     * Místo realizace zakázky ve tvaru pro aplikaci, stejné u zakázky v místnosti i na kartě návrhu.
     *
     * @return array{address: string, verified: bool}|null `null` = zakázka místo nemá
     */
    public static function site(Job $job): ?array
    {
        $site = $job->site();

        return $site === null ? null : ['address' => $site->address, 'verified' => $site->verified()];
    }
}
