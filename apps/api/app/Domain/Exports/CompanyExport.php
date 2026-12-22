<?php

namespace App\Domain\Exports;

use App\Domain\Exports\Actions\FinishExport;
use App\Domain\Exports\Actions\StartExport;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Export dat firmy (CONTEXT: Export, #71): jedna žádost „Odnes si všechno“ a jak dopadla. Patří firmě, vidí ho každý
 * její člen (každý je vlastník). Zapisují ho jen {@see StartExport} a {@see FinishExport}; model nikdo neukládá.
 *
 * @property string $id
 * @property string $company_id
 * @property string $requested_by uživatel, který o export požádal
 * @property 'preparing'|'ready'|'failed' $state {@see self::PREPARING}, {@see self::READY}, nebo {@see self::FAILED}
 * @property int $missing kolik věcí se do archivu nedostalo
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $expires_at do kdy jde archiv stáhnout; jen hotový export
 * @property CarbonImmutable $created_at
 */
final class CompanyExport extends Model
{
    use BelongsToCompany, HasUuids;

    public const string PREPARING = 'preparing';

    public const string READY = 'ready';

    public const string FAILED = 'failed';

    /** Jak dlouho jde hotový archiv stáhnout (#71: „odkaz ke stažení na 24 hodin“). */
    public const int VALID_HOURS = 24;

    protected $table = 'company_exports';

    protected $guarded = ['*'];

    /** Hotový export, kterému platnost skončila: archiv už stáhnout nejde. */
    public function expired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo(CarbonImmutable::now());
    }

    protected function casts(): array
    {
        return [
            'missing' => 'integer',
            'ready_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
