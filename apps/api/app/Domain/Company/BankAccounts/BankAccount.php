<?php

namespace App\Domain\Company\BankAccounts;

use App\Support\Tenancy\BelongsToCompany;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Bankovní účet firmy (#271): české číslo účtu a z něj dopočítaný IBAN. Firma jich může mít víc, nejvýš jeden je
 * výchozí a ten jde do snapshotu dodavatele na dokladu. Patří k údajům firmy, takže změny chrání verze firmy.
 * Číslo účtu OSVČ je osobní údaj: patří sem a do dokladu, ne do logu událostí (ADR 0040).
 *
 * @property string $id
 * @property string $company_id
 * @property string|null $prefix předčíslí bez nul zleva
 * @property string $number číslo účtu bez nul zleva
 * @property string $bank_code kód banky
 * @property string $iban
 * @property bool $is_default
 */
final class BankAccount extends Model
{
    use BelongsToCompany, HasUuids;

    protected $table = 'company_bank_accounts';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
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
