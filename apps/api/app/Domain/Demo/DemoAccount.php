<?php

namespace App\Domain\Demo;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\RenameCompany;
use App\Domain\Company\Actions\SetTradeAndRegion;
use App\Domain\Company\Company;
use App\Domain\Users\Actions\RenameUser;
use App\Models\User;
use App\Support\Database\Transaction;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use RuntimeException;

/**
 * Účet místní ukázky (#570): jméno, název a obor firmy a ukázková data. Volá ho registrace i `demo:seed`.
 * Region ukázka nemá: zakladatel ho neurčil, takže v kontextu modelu chybí (#571).
 * Vše je v jedné transakci a každé selhání je výjimka: účet nezůstane napůl ani tiše bez dat.
 */
final readonly class DemoAccount
{
    public const string USER_NAME = 'Josef Novák';

    public const string COMPANY_NAME = 'Podlahy Josef Novák';

    public const string TRADE = 'podlahy';

    public function __construct(
        private Actions $actions,
        private DemoData $data,
    ) {}

    /** Vrací, jestli přibyly termíny ({@see DemoData::seed()}). Stejné jméno, název ani obor se nezapisují znovu. */
    public function prepare(string $companyId, string $userId): bool
    {
        return Transaction::run(function () use ($companyId, $userId): bool {
            $name = UserContext::run($userId, fn () => User::query()->whereKey($userId)->value('name'));
            if ($name !== self::USER_NAME) {
                self::ok($this->actions->run(Actor::user($userId), new RenameUser(self::USER_NAME)));
            }

            $company = CompanyContext::run($companyId, fn () => Company::current());
            if ($company->name !== self::COMPANY_NAME) {
                self::ok($this->actions->run(Actor::tradesman($companyId, $userId), new RenameCompany(self::COMPANY_NAME, $company->version)));
                $company = CompanyContext::run($companyId, fn () => Company::current());
            }
            if ($company->trade !== self::TRADE) {
                self::ok($this->actions->run(Actor::tradesman($companyId, $userId), new SetTradeAndRegion(self::TRADE, $company->region, $company->version)));
            }

            return $this->data->seed($companyId, $userId);
        });
    }

    private static function ok(Result $result): void
    {
        if (! $result->ok()) {
            throw new RuntimeException('Ukázkový účet nešlo vyplnit: '.$result->reason);
        }
    }
}
