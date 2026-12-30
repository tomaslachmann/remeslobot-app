<?php

namespace App\Domain\Exports;

use App\Domain\Exports\Actions\BeginExport;
use App\Domain\Exports\Actions\FinishExport;
use App\Domain\Exports\Actions\SharePack;
use App\Domain\Exports\Actions\StartExport;
use App\Domain\Exports\Kinds\AccountantPack\Monthly\MonthlyPackCommand;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Domain\Exports\Messages\PackLink;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Export dat firmy (CONTEXT: Export, #71): jedna žádost o archiv druhu z {@see ExportKinds}
 * (všechna data, nebo balík pro účetní za měsíc) a jak dopadla. Patří firmě, vidí ho každý
 * její člen (každý je vlastník). Zapisují ho jen {@see StartExport}, {@see BeginExport},
 * {@see FinishExport} a {@see SharePack}; model nikdo neukládá.
 *
 * @property string $id
 * @property string $company_id
 * @property string $kind jméno druhu z {@see ExportKinds}
 * @property string|null $month první den měsíce, za který export je, `Y-m-d`; `null` u druhu bez období
 * @property string $requested_by uživatel, který o export požádal
 * @property 'preparing'|'ready'|'failed' $state {@see self::PREPARING}, {@see self::READY}, nebo {@see self::FAILED}
 * @property int $missing kolik věcí se do archivu nedostalo
 * @property CarbonImmutable|null $started_at kdy ho úloha začala skládat, naposledy; `null`, dokud čeká ve frontě
 * @property CarbonImmutable|null $ready_at
 * @property CarbonImmutable|null $expires_at do kdy jde archiv stáhnout; jen hotový export
 * @property string|null $link_token_hash otisk tokenu odkazu bez přihlášení ({@see PackLink}); `null`, dokud ho účetní nedostala
 * @property bool $self_started složila ho Bára sama od sebe ({@see MonthlyPackCommand}): hotový se nabídne nebo pošle místo oznámení; ne na přání
 * @property int $version zvedá ji každý zápis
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

    /** Export, který se skládá déle, nemá kdo dokončit (ztracená úloha): platí za neúspěšný a neblokuje další. */
    public const int STUCK_AFTER_HOURS = 2;

    /** Jak dlouho smí čekat ve frontě (jeden worker pro všechny firmy), než platí za ztracený i ten, který nikdo skládat nezačal. */
    public const int QUEUED_AT_MOST_HOURS = 24;

    protected $table = 'company_exports';

    protected $guarded = ['*'];

    /** Hotový export, kterému platnost skončila: archiv už stáhnout nejde. */
    public function expired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->lessThanOrEqualTo(CarbonImmutable::now());
    }

    /** Připravuje se a dokončí se; zaseknutý ({@see self::stuck()}) už ne. */
    public function running(): bool
    {
        return $this->state === self::PREPARING && ! $this->stuck();
    }

    /** Hotový a jde ještě stáhnout. */
    public function downloadable(): bool
    {
        return $this->state === self::READY && ! $this->expired();
    }

    /** Skládá se, nebo na skládání čeká tak dlouho, že ho už nikdo nedokončí. */
    public function stuck(): bool
    {
        $until = $this->started_at?->addHours(self::STUCK_AFTER_HOURS) ?? $this->created_at->addHours(self::QUEUED_AT_MOST_HOURS);

        return $this->state === self::PREPARING && $until->lessThan(CarbonImmutable::now());
    }

    /** Poslední export druhu `$kind` (a měsíce `$month`) firmy v kontextu; běžící je vždy ten poslední. */
    public static function newest(string $kind = ExportKinds::DEFAULT, ?string $month = null): ?self
    {
        return self::query()->where('kind', $kind)->where('month', $month)->orderByDesc('created_at')->orderByDesc('id')->first();
    }

    protected function casts(): array
    {
        return [
            'missing' => 'integer',
            'started_at' => 'immutable_datetime',
            'ready_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
        ];
    }
}
