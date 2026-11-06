<?php

namespace App\Console\Commands\Dev;

use App\Domain\Company\Company;
use App\Domain\Demo\DemoGuard;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Vývojový příkaz simulátoru zákazníka (#545): mimo doménu, jen místně. Pojistka je táž jako
 * u místní ukázky ({@see DemoGuard}): `APP_ENV=local` a falešné SMS, aby odpověď Báry na
 * simulovanou zprávu nikam neodešla. Odmítnutí se hlásí jako u `demo:seed`.
 */
abstract class DevCommand extends Command
{
    /** Vypíše, proč příkaz nesmí běžet; `true`, když nesmí. Ptá se dřív, než se cokoli přečte nebo zapíše. */
    protected function refused(): bool
    {
        $refusal = DemoGuard::refusal($this->getName() ?? 'dev');
        if ($refusal !== null) {
            $this->error($refusal);
        }

        return $refusal !== null;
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
}
