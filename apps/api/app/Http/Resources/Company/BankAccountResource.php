<?php

namespace App\Http\Resources\Company;

use App\Domain\Company\BankAccounts\BankAccount;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Bankovní účet firmy ke čtení (#1559): české číslo, jak ho píše doklad („19-2000145399/0800“), IBAN a jestli je
 * výchozí (na ten platí zákazníci). Měnit účty jde jen přes Báru a karty.
 *
 * @property BankAccount $resource
 */
final class BankAccountResource extends JsonResource
{
    /** @return array{number: string, iban: string, default: bool} */
    public function toArray(Request $request): array
    {
        return $this->resource->described();
    }
}
