<?php

namespace App\Domain\Company\BankAccounts;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Bankovní účet firmy (#271): české číslo účtu a z něj dopočítaný IBAN. Firma jich může mít víc, nejvýš jeden je
 * výchozí a ten jde do snapshotu dodavatele na dokladu. Patří k údajům firmy, takže změny chrání verze firmy.
 * Číslo účtu OSVČ je osobní údaj: patří sem a do dokladu, ne do logu událostí (ADR 0040).
 *
 * Odebraný účet (`removed_at`, #82) zůstává jako explicitní stav (ADR 0038), ale nikde se nenabízí: dotazy modelu
 * ho nevidí (rozsah `live`), výchozí být nemůže (CHECK) a vybrat ho u dokladu ani nastavit výchozím nejde
 * ({@see self::chosen()}). Vystavené doklady nesou vlastní snímek účtu a odebrání je nemění.
 *
 * @property string $id
 * @property string $company_id
 * @property string|null $prefix předčíslí bez nul zleva
 * @property string $number číslo účtu bez nul zleva
 * @property string $bank_code kód banky
 * @property string $iban
 * @property bool $is_default
 * @property CarbonImmutable|null $removed_at
 */
final class BankAccount extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'company_bank_accounts';

    protected $guarded = [];

    /** Kód odmítnutí odebraného účtu, který někdo zvolil (u dokladu, jako výchozí). */
    public const string REMOVED = 'bank_account_removed';

    protected static function booted(): void
    {
        self::addGlobalScope('live', fn (Builder $query) => $query->whereNull('removed_at'));
    }

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'removed_at' => 'immutable_datetime'];
    }

    /**
     * Účet firmy z kontextu, který někdo výslovně zvolil (podle ID z příkazu nebo karty), i odebraný, aby šlo
     * odebrání odmítnout kódem, ne 404. Účet jiné firmy nebo ID, které není UUID, není ničí (HTTP 404, jako
     * {@see AggregateLookup}).
     *
     * @throws Rejection `bank_account_removed`, když je účet odebraný
     * @throws ModelNotFoundException když účet firma nemá
     */
    public static function chosen(string $id): self
    {
        // Jako `AggregateLookup::find`, jen bez rozsahu `live`: ID, které není UUID, by v SQL bylo chybou 500.
        if (! Str::isUuid($id)) {
            throw (new ModelNotFoundException)->setModel(self::class, [$id]);
        }
        $account = self::query()->withoutGlobalScope('live')->findOrFail($id);
        if ($account->removed_at !== null) {
            throw new Rejection(self::REMOVED, 'Tenhle bankovní účet firma odebrala. Vyber jiný účet.', ['bank_account_id' => $account->id]);
        }

        return $account;
    }

    /** Výchozí účet firmy z kontextu; `null`, dokud firma žádný účet nemá. */
    public static function defaultAccount(): ?self
    {
        return self::query()->where('is_default', true)->first();
    }

    /**
     * Sloupce účtu z českého čísla.
     *
     * @return array{prefix: string|null, number: string, bank_code: string, iban: string}
     */
    public static function columns(CzechAccountNumber $account): array
    {
        return ['prefix' => $account->prefix, 'number' => $account->number, 'bank_code' => $account->bankCode, 'iban' => $account->iban->value];
    }

    /**
     * Účet ve snapshotu dodavatele: zápis pro doklad a IBAN pro QR platbu.
     *
     * @return array{number: string, iban: string}
     */
    public function snapshot(): array
    {
        return [
            'number' => CzechAccountNumber::format($this->prefix, $this->number, $this->bank_code),
            'iban' => $this->iban,
        ];
    }
}
