<?php

namespace App\Http\Resources\Exports;

use App\Domain\Exports\CompanyExport;
use App\Http\Controllers\Exports\ExportController;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\URL;

/**
 * Export dat firmy, jak ho vidí její člen. Odkaz ke stažení má jen hotový
 * export, dokud platí; hotový po konci platnosti je `expired`, i když ho úklid ještě nesmazal.
 *
 * @property CompanyExport $resource
 */
final class CompanyExportResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, state: 'preparing'|'ready'|'expired'|'failed', requested_at: string, expires_at: string|null, download_url: string|null, missing: int} */
    public function toArray(Request $request): array
    {
        $export = $this->resource;
        $downloadable = $export->state === CompanyExport::READY && ! $export->expired();

        return [
            'id' => $export->id,
            'state' => $export->state === CompanyExport::READY && ! $downloadable ? 'expired' : $export->state,
            'requested_at' => $export->created_at->toIso8601String(),
            'expires_at' => $export->expires_at?->toIso8601String(),
            'download_url' => $downloadable ? url(URL::temporarySignedRoute(
                ExportController::ARCHIVE_ROUTE, $export->expires_at, ['company' => $export->company_id, 'export' => $export->id], absolute: false,
            )) : null,
            'missing' => $export->missing,
        ];
    }
}
