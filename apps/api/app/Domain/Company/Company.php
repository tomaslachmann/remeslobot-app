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
        // Firmu jde změnit nebo smazat jen v `CompanyContext::run()` za ni samotnou
        // (RLS by jinak jen tiše nic nezměnila).
        $guard = function (self $company): void {
            // Původní ID: změněné ID by jinak prošlo kontrolou a WITH CHECK by ho shodil až v databázi.
            $id = $company->getOriginal('id');

            if (! is_string($id) || strtolower($id) !== CompanyContext::writing($company->getConnection()->getName())) {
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
