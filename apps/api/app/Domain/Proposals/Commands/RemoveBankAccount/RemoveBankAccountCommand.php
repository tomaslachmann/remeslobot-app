<?php

namespace App\Domain\Proposals\Commands\RemoveBankAccount;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\RemoveBankAccount;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Proposals\Commands\AddBankAccount\AddBankAccountCommand;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Zrušit účet …?“ (#1558, „účet u ČSOB už nemám“): účet firmy zruší až souhlas řemeslníka s podpisem zařízení
 * ({@see RemoveBankAccount}: vždy potvrzení a podpis jako přidání a změna výchozího, zakladatel 22. 11. 2026 v #271).
 * Zrušení je stav, ne smazání; vystavené doklady nesou účet ve snímku a nemění se. Návrh zakládá nástroj
 * `propose_bank_account` (operace `remove`). Vstup je účet firmy a verze firmy, kterou Bára viděla; text karty ukáže
 * číslo účtu a IBAN z uloženého účtu a u jediného účtu i to, že faktura převodem pak bez účtu neprojde.
 */
final readonly class RemoveBankAccountCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'remove_bank_account';

    private const string CODE = 'invalid_payload';

    public function __construct(private Actions $actions) {}

    /** @return array{expected_version: int, bank_account_id: string} */
    public static function input(int $version, string $bankAccountId): array
    {
        return ['expected_version' => $version, 'bank_account_id' => $bankAccountId];
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'zrušení bankovního účtu';
    }

    /**
     * „Zrušit účet 123/0600 (IBAN CZ91 …)? Na další doklady už nepůjde, vystavené doklady se nemění.“
     * U jediného účtu firmy navíc, že faktura převodem pak bez účtu neprojde.
     */
    public function text(array $input): ?string
    {
        try {
            $account = self::account($input);
        } catch (Rejection) {
            return null;
        }
        $only = ! BankAccount::live()->whereKeyNot($account->id)->exists();

        return sprintf(
            'Zrušit účet %s? Na další doklady už nepůjde, vystavené doklady se nemění.%s',
            AddBankAccountCommand::shown($account->snapshot()['number'], $account->iban),
            $only ? ' Je to jediný účet firmy: fakturu převodem pak nepůjde vystavit, dokud nepřidáš jiný účet.' : '',
        );
    }

    /** @throws Rejection neplatný vstup, cizí, neznámý nebo zrušený účet, `bank_account_is_default` */
    public function validate(array $input, SubjectRef $subject): void
    {
        RemoveBankAccount::refuseDefault(self::account($input));
    }

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->actions->run($actor, RemoveBankAccount::fromApproved($command), $command->idempotencyKey, $command->signature);
    }

    /**
     * Živý účet firmy ze vstupu; účet jiné firmy pod RLS neexistuje, zrušený se nenabízí.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection
     */
    private static function account(array $input): BankAccount
    {
        PayloadFields::only($input, ['expected_version', 'bank_account_id'], [], self::CODE);
        PayloadFields::count($input, 'expected_version', self::CODE);

        return BankAccount::live()->find(PayloadFields::id($input, 'bank_account_id', self::CODE))
            ?? throw new Rejection(self::CODE, 'Takový účet firma nemá.');
    }
}
