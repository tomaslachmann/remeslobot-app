<?php

namespace App\Domain\Company;

use App\Support\Tenancy\CompanyContext;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Firma (CONTEXT: Firma). Všechna data patří právě jedné firmě.
 *
 * @property string $id
 * @property string $slug
 * @property string $name
 * @property string $timezone
 * @property string $mode
 */
final class Company extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected static function booted(): void
    {
        // Firmu jde změnit nebo smazat jen v jejím vlastním kontextu
        // (RLS by jinak jen tiše nic nezměnila).
        $guard = function (self $company): void {
            if (strtolower($company->id) !== CompanyContext::require()) {
                throw new LogicException('Firma jde měnit jen ve vlastním kontextu.');
            }
        };

        self::updating($guard);
        self::deleting($guard);
    }

    protected function casts(): array
    {
        return [
            'vat_payer' => 'boolean',
            'version' => 'integer',
        ];
    }
}
