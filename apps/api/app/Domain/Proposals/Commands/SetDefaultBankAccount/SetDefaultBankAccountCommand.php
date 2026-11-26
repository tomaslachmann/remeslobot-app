<?php

namespace App\Domain\Proposals\Commands\SetDefaultBankAccount;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\SetDefaultBankAccount;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Proposals\Commands\AddBankAccount\AddBankAccountCommand;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Nastavit účet … jako výchozí?“ (#1557, „plať mi teď na Fio“): výchozí účet firmy změní až souhlas
 * řemeslníka s podpisem zařízení ({@see SetDefaultBankAccount}, zakladatel 22. 11. 2026 v #271: „Vždy potvrdit
 * + podpis“). Návrh zakládá nástroj `propose_bank_account` u účtu, který firma už má. Vstup je účet firmy a verze
 * firmy, kterou Bára viděla; text karty ukáže číslo účtu a IBAN z uloženého účtu. Vystavené doklady se nemění.
 */
final readonly class SetDefaultBankAccountCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'set_default_bank_account';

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
        return 'změnu výchozího bankovního účtu';
    }

    /** „Nastavit účet 2000145399/0800 (IBAN CZ65 …) jako výchozí? Zákazníci na něj budou platit na dalších dokladech místo na 19-123457/0100.“ */
    public function text(array $input): ?string
    {
        try {
            $account = self::account($input);
        } catch (Rejection) {
            return null;
        }
        $instead = BankAccount::defaultAccount()?->snapshot()['number'];

        return sprintf(
            'Nastavit účet %s jako výchozí? Zákazníci na něj budou platit na dalších dokladech%s.',
            AddBankAccountCommand::shown($account->snapshot()['number'], $account->iban),
            $instead === null ? '' : ' místo na '.$instead,
        );
    }

    /** @throws Rejection neplatný vstup, cizí nebo neznámý účet, `already_default` */
    public function validate(array $input, SubjectRef $subject): void
    {
        if (self::account($input)->is_default) {
            throw new Rejection('already_default', 'Tenhle účet už je výchozí.');
        }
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
        /** @var array{expected_version: int, bank_account_id: string} $input */
        $input = $command->input;
        $action = new SetDefaultBankAccount($input['bank_account_id'], $input['expected_version'], $command->signedMessage());

        return $this->actions->run($actor, $action, $command->idempotencyKey, $command->signature);
    }

    /**
     * Účet firmy ze vstupu; účet jiné firmy pod RLS neexistuje.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws Rejection
     */
    private static function account(array $input): BankAccount
    {
        PayloadFields::only($input, ['expected_version', 'bank_account_id'], [], self::CODE);
        PayloadFields::count($input, 'expected_version', self::CODE);

        return BankAccount::query()->find(PayloadFields::id($input, 'bank_account_id', self::CODE))
            ?? throw new Rejection(self::CODE, 'Takový účet firma nemá.');
    }
}
