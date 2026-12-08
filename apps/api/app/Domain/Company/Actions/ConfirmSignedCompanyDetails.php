<?php

namespace App\Domain\Company\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsNoCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Company\Details\CompanyDetails;
use App\Domain\Proposals\Commands\ApprovedCommand;

/**
 * Údaje firmy ze schválené karty, která mění IČO nebo plátcovství DPH (#1498, zakladatel 25. 11. 2026: „Podpis jen
 * DPH a IČO (Doporučeno)“): bez platného podpisu zařízení se neprovede a povolení oblasti podpis nenahradí (akce nenese
 * `GrantReplacesSignature`). Podepsaná je zpráva souhlasu s kartou, takže souhlas nejde přenést na jiné údaje ani
 * jinou kartu (jako `AddBankAccount::fromApproved()`). Zápis je týž jako {@see ConfirmCompanyDetails}, ověřený podpis
 * mu jde v kontextu.
 */
final readonly class ConfirmSignedCompanyDetails implements ConcernsNoCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion, RequiresSignature, WithoutArea
{
    private function __construct(public CompanyDetails $details, public int $expectedVersion, public string $approvedMessage) {}

    /** Údaje ověřil modul příkazu, zprávu souhlasu dá schválená karta; zvenku ji předat nejde. */
    public static function fromApproved(ApprovedCommand $command, CompanyDetails $details, int $expectedVersion): self
    {
        return new self($details, $expectedVersion, $command->signedMessage());
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return (new ConfirmCompanyDetails($this->details, $this->expectedVersion))->handle($context);
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage;
    }
}
