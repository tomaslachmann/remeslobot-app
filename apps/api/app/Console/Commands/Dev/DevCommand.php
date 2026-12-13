<?php

namespace App\Console\Commands\Dev;

use App\Domain\Company\Company;
use App\Domain\Demo\DemoGuard;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Vývojový příkaz simulátoru zákazníka (#545): mimo doménu, jen místně. Pustí ho táž pojistka
 * jako místní ukázku ({@see DemoGuard::allows()}): `APP_ENV=local` a falešné SMS, aby odpověď
 * Báry na simulovanou zprávu nikam neodešla. Odmítnutí se hlásí jako u `demo:seed`.
 *
 * TODO(#244): pojistka hlídá jen ovladač SMS. Odeslání e-mailu má zatím jen falešný ovladač (nikam neposílá); až přibude
 * ovladač Amazon SES, musí hlídat i `email.driver`, jinak odpověď na `--channel=email` odejde na skutečnou adresu z `--from`.
 */
abstract class DevCommand extends Command
{
    /** Vypíše, proč příkaz nesmí běžet; `true`, když nesmí. Ptá se dřív, než se cokoli přečte nebo zapíše. */
    protected function refused(): bool
    {
        if (DemoGuard::allows()) {
            return false;
        }
        $this->error("{$this->getName()} je dostupné jen v APP_ENV=local se SMS_DRIVER=fake.");

        return true;
    }

    /** ID firmy z `--company`, nebo `null` s vypsanou chybou, když taková firma není. */
    protected function companyId(): ?string
    {
        $id = $this->option('company');
        if (! is_string($id) || trim($id) === '') {
            $this->error('Zadej --company s ID firmy (companies[].id z GET /api/me).');

            return null;
        }
        // Firma jiného ID pod RLS není vidět stejně jako neexistující.
        if (! Str::isUuid($id) || ! CompanyContext::run($id, fn () => Company::query()->whereKey($id)->exists())) {
            $this->error("Firma {$id} neexistuje.");

            return null;
        }

        return $id;
    }

    /**
     * Celé kladné číslo z volby `$name`; bez hodnoty `$default`. Neplatná hodnota (`abc`, `0`)
     * vypíše chybu a vrátí `false`.
     *
     * @template T of int|null
     *
     * @param  T  $default
     * @return int|false|T
     */
    protected function positiveOption(string $name, ?int $default): int|false|null
    {
        $value = $this->option($name);
        if ($value === null) {
            return $default;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($number === false) {
            $this->error("--{$name} musí být celé kladné číslo.");
        }

        return $number;
    }
}
