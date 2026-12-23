<?php

namespace App\Domain\People\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\ExpectsVersion;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\WithoutArea;
use App\Domain\Proposals\Commands\ApprovedCommand;

/**
 * Fakturační údaje člověka ze schválené karty, která mění jeho IČO (#1572, zakladatel 25. 11. 2026: „Face ID při změně
 * IČO“): bez platného podpisu zařízení se neprovede a povolení oblasti podpis nenahradí (akce nenese
 * `GrantReplacesSignature`). Podepsaná je zpráva souhlasu s kartou, takže souhlas nejde přenést na jiné údaje ani jinou
 * kartu (jako `ConfirmSignedCompanyDetails`). Zápis je týž jako {@see SetPersonBillingDetails}, ověřený podpis mu jde
 * v kontextu.
 *
 * Vstup nese tytéž osobní údaje jako nepodepsaný zápis, proto taky {@see PersonalInput}; zpráva souhlasu nese
 * otisk karty s těmi údaji. Platí to pro každý příkaz ze schválené karty: důkazem souhlasu je návrh, který si otisk
 * a podpis po výmazu nechá, vstup příkazu je jen jejich kopie.
 */
final readonly class SetSignedPersonBillingDetails implements ConcernsCustomer, ConfirmUntilGranted, CustomerNever, ExpectsVersion, PersonalInput, RequiresSignature, WithoutArea
{
    public int $expectedVersion;

    private function __construct(public SetPersonBillingDetails $change, public string $approvedMessage)
    {
        $this->expectedVersion = $change->expectedVersion;
    }

    public static function personalInput(): array
    {
        return ['change', 'approvedMessage'];
    }

    /** Údaje ověřil modul příkazu, zprávu souhlasu dá schválená karta; zvenku ji předat nejde. */
    public static function fromApproved(ApprovedCommand $command, SetPersonBillingDetails $change): self
    {
        return new self($change, $command->signedMessage());
    }

    public function customerId(): string
    {
        return $this->change->customerId();
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return $this->change->handle($context);
    }

    public function signedMessage(Actor $actor): string
    {
        return $this->approvedMessage;
    }
}
