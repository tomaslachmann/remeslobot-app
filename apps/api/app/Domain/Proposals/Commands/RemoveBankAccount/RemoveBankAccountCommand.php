<?php

namespace App\Domain\Proposals\Commands\RemoveBankAccount;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Actions\RemoveBankAccount;
use App\Domain\Proposals\Commands\AddBankAccount\AddBankAccountCommand;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\SetDefaultBankAccount\SetDefaultBankAccountCommand;
use App\Domain\Proposals\Subjects\SubjectRef;

/**
 * Karta „Zrušit účet …?“ (#1558, „účet u ČSOB už nemám“): účet firmy zruší až souhlas řemeslníka s podpisem zařízení
 * ({@see RemoveBankAccount}: vždy potvrzení a podpis; zakladatel 22. 11. 2026 v #271 rozhodl podpis u přidání a změny
 * výchozího účtu, u zrušení je podpis převzatý z akce #1842 a čeká na jeho rozhodnutí).
 * Zrušení je stav, ne smazání; vystavené doklady nesou účet ve snímku a nemění se. Návrh zakládá nástroj
 * `propose_bank_account` (operace `remove`). Vstup je účet firmy a verze firmy, kterou Bára viděla; text karty ukáže
 * číslo účtu a IBAN z uloženého účtu a u jediného účtu i to, že faktura převodem pak bez účtu neprojde.
 */
final readonly class RemoveBankAccountCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'remove_bank_account';

    public function __construct(private Actions $actions) {}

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
            $account = SetDefaultBankAccountCommand::account($input);
        } catch (Rejection) {
            return null;
        }
        $only = ! RemoveBankAccount::firmHasOthers($account);

        return sprintf(
            'Zrušit účet %s? Na další doklady už nepůjde, vystavené doklady se nemění.%s',
            AddBankAccountCommand::shown($account->snapshot()['number'], $account->iban),
            $only ? ' Je to jediný účet firmy: fakturu převodem pak nepůjde vystavit, dokud nepřidáš jiný účet.' : '',
        );
    }

    /** @throws Rejection neplatný vstup, cizí, neznámý nebo zrušený účet, `bank_account_is_default` */
    public function validate(array $input, SubjectRef $subject): void
    {
        RemoveBankAccount::refuseDefault(SetDefaultBankAccountCommand::account($input));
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
}
