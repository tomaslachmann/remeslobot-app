<?php

namespace App\Domain\Proposals\Commands\AddBankAccount;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\AddBankAccount;
use App\Domain\Company\BankAccounts\BankAccount;
use App\Domain\Company\BankAccounts\CzechAccountNumber;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Přidat účet …?“ (#1557): bankovní účet, který řemeslník řekl Báře, přidá až jeho souhlas s podpisem
 * zařízení ({@see AddBankAccount}, zakladatel 22. 11. 2026 v #271: „Vždy potvrdit + podpis“). Návrh zakládá nástroj
 * `propose_bank_account`. Vstup je číslo účtu v jednom tvaru, volba výchozího a verze firmy, kterou Bára viděla:
 * jiná změna firmy mezitím skončí konfliktem verze a nic se nezapíše. Text karty skládá ze vstupu číslo účtu
 * a dopočtený IBAN, takže karta nemůže ukázat jiný účet, než jaký se přidá.
 */
final readonly class AddBankAccountCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'add_bank_account';

    private const array FIELDS = ['expected_version', 'account_number', 'make_default'];

    private const string CODE = 'invalid_payload';

    public function __construct(private Actions $actions) {}

    /**
     * Vstup příkazu; číslo účtu v jednom tvaru (bez nul zleva a mezer).
     *
     * @return array{expected_version: int, account_number: string, make_default: bool}
     *
     * @throws Rejection `invalid_account_number`
     */
    public static function input(int $version, string $accountNumber, bool $makeDefault): array
    {
        return ['expected_version' => $version, 'account_number' => CzechAccountNumber::parse($accountNumber)->formatted(), 'make_default' => $makeDefault];
    }

    /** Účet na kartě a pro Báru: „2000145399/0800 (IBAN CZ65 0800 0000 0020 0014 5399)“. */
    public static function shown(string $number, string $iban): string
    {
        return sprintf('%s (IBAN %s)', $number, trim(chunk_split($iban, 4, ' ')));
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'přidání bankovního účtu';
    }

    /**
     * „Přidat účet 2000145399/0800 (IBAN CZ65 …) jako výchozí? Zákazníci na něj budou platit na dalších dokladech.“
     * Bez výchozího: „Přidat účet …? Výchozí zůstane 19-123457/0100.“ První účet firmy je výchozí vždy.
     */
    public function text(array $input): ?string
    {
        try {
            [$account, $makeDefault] = self::account($input);
        } catch (Rejection) {
            return null;
        }
        $default = BankAccount::defaultAccount();
        if ($makeDefault || $default === null) {
            return sprintf('Přidat účet %s jako výchozí? Zákazníci na něj budou platit na dalších dokladech.', self::shown($account->formatted(), $account->iban->value));
        }

        return sprintf('Přidat účet %s? Výchozí zůstane %s.', self::shown($account->formatted(), $account->iban->value), $default->snapshot()['number']);
    }

    /** @throws Rejection neplatný vstup, `invalid_account_number`, `bank_account_exists` */
    public function validate(array $input, SubjectRef $subject): void
    {
        [$account] = self::account($input);
        if (BankAccount::query()->where('iban', $account->iban->value)->exists()) {
            throw new Rejection('bank_account_exists', 'Tenhle účet už firma má.');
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
        /** @var array{expected_version: int, account_number: string, make_default: bool} $input */
        $input = $command->input;
        $action = new AddBankAccount($input['account_number'], $input['make_default'], $input['expected_version'], $command->signedMessage());

        return $this->actions->run($actor, $action, $command->idempotencyKey, $command->signature);
    }

    /**
     * Číslo účtu a volba výchozího ze vstupu.
     *
     * @param  array<string, mixed>  $input
     * @return array{0: CzechAccountNumber, 1: bool}
     *
     * @throws Rejection
     */
    private static function account(array $input): array
    {
        PayloadFields::only($input, self::FIELDS, [], self::CODE);
        PayloadFields::count($input, 'expected_version', self::CODE);

        return [CzechAccountNumber::parse(PayloadFields::text($input, 'account_number', self::CODE)), PayloadFields::flag($input, 'make_default', self::CODE)];
    }
}
