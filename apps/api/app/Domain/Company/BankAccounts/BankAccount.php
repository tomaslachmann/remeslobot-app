<?php

namespace App\Domain\Company\BankAccounts;

use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\Rejection;
use App\Support\Tenancy\BelongsToCompany;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Bankovní účet firmy (#271): české číslo účtu a z něj dopočítaný IBAN. Firma jich může mít víc, nejvýš jeden je
 * výchozí a ten jde do snapshotu dodavatele na dokladu. Patří k údajům firmy, takže změny chrání verze firmy.
 * Číslo účtu OSVČ je osobní údaj: patří sem a do dokladu, ne do logu událostí (ADR 0040).
 *
 * Odebraný účet (`removed_at`, #82) zůstává jako explicitní stav (ADR 0038), ale nikde se nenabízí: kdo čte účty
 * firmy, čte výslovně jen živé ({@see self::live()}), výchozí být nemůže (CHECK) a vybrat ho u dokladu ani nastavit
 * výchozím nejde ({@see self::chosen()}). Vystavené doklady nesou vlastní snímek účtu a odebrání je nemění.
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

    protected function casts(): array
    {
        return ['is_default' => 'boolean', 'removed_at' => 'immutable_datetime'];
    }

    /**
     * Živé (neodebrané) účty firmy z kontextu: čtení, které účty nabízí nebo počítá, začíná tady.
     *
     * @return Builder<self>
     */
    public static function live(): Builder
    {
        return self::query()->whereNull('removed_at');
    }

    /**
     * Účet firmy z kontextu, který někdo výslovně zvolil (podle ID z příkazu nebo karty), i odebraný, aby šlo
     * odebrání odmítnout kódem, ne 404. Účet jiné firmy nebo ID, které není UUID, není ničí (HTTP 404,
     * {@see AggregateLookup}).
     *
     * @throws Rejection `bank_account_removed`, když je účet odebraný
     * @throws ModelNotFoundException když účet firma nemá
     */
    public static function chosen(string $id): self
    {
        $account = AggregateLookup::find(self::class, $id);
        if ($account->removed_at !== null) {
            throw new Rejection(self::REMOVED, 'Tenhle bankovní účet firma odebrala. Vyber jiný účet.', ['bank_account_id' => $account->id]);
        }

        return $account;
    }

    /**
     * Živé účty firmy z kontextu, jak je čte Bára (`list_bank_accounts`) i aplikace (údaje firmy, #1559):
     * výchozí první, ostatní podle přidání.
     *
     * @return Collection<int, self>
     */
    public static function listed(): Collection
    {
        return self::live()->orderByDesc('is_default')->orderBy('created_at')->orderBy('id')->get();
    }

    /**
     * Účet ke čtení: zápis čísla, IBAN a jestli je výchozí.
     *
     * @return array{number: string, iban: string, default: bool}
     */
    public function described(): array
    {
        return [...$this->snapshot(), 'default' => $this->is_default];
    }

    /** Výchozí účet firmy z kontextu; `null`, dokud firma žádný účet nemá. */
    public static function defaultAccount(): ?self
    {
        return self::live()->where('is_default', true)->first();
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
