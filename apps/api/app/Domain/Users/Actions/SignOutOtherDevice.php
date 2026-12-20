<?php

namespace App\Domain\Users\Actions;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\RequiresSignature;
use App\Domain\Actions\UserAction;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Users\Devices\OwnDevices;
use App\Support\Json\CanonicalJson;

/**
 * Odhlášení jiného zařízení uživatele (#515, zakladatel 5. 11. 2026 v #275: „Oznámit a nechat zrušit“),
 * typicky ztraceného telefonu: smaže jeho tokeny i zařízení s podpisovým klíčem stejně jako
 * {@see SignOutDevice}. Jde o identitu, proto vždy s podpisem zařízení, ze kterého uživatel odhlašuje
 * (rozhodnutí orchestrátora v ticketu). Zařízení, ze kterého požadavek přišel, se touto cestou neodhlašuje
 * (`current_device`): to je obyčejné odhlášení `DELETE /auth/token`.
 *
 * Podpis váže uživatele, zařízení a jeho poslední přihlášení (`signed_in_at` ze seznamu zařízení, na sekundy,
 * {@see OwnDevices}): po novém přihlášení na zařízení (i se stejným ID, i bez odhlášení) starý podpis neplatí.
 * Podepsat smí klíč kteréhokoli zařízení uživatele, i odhlašovaného. Zařízení, které už není (odhlášené, cizí)
 * nebo se mezitím přihlásilo znovu, nic nemění a výsledek je `signed_out: false`; ze schválené karty je nové přihlášení
 * odmítnutí ({@see self::SIGNED_IN_AGAIN}), aby karta neskončila jako úspěch.
 *
 * Z rozhovoru ji navrhne Bára kartou `sign_out_device` (#1633, {@see self::fromApproved()}): podepsaná je zpráva souhlasu
 * s kartou a aktuální je zařízení, které souhlas podepsalo (z něj uživatel kartu schvaluje).
 */
final readonly class SignOutOtherDevice implements RequiresSignature, UserAction
{
    /** Odhlašuje se zařízení, ze kterého požadavek přišel. */
    public const string CURRENT_DEVICE = 'current_device';

    /** Na zařízení se mezi kartou a souhlasem s ní někdo znovu přihlásil (jen cesta z karty). */
    public const string SIGNED_IN_AGAIN = 'signed_in_again';

    private function __construct(public string $deviceId, public string $signedInAt, public ?string $currentDeviceId, public ?string $approvedMessage = null) {}

    /** Přímé odhlášení z Účtu: zařízení podepisuje obsah akce, aktuální je zařízení, ze kterého požadavek přišel. */
    public static function direct(string $deviceId, string $signedInAt, ?string $currentDeviceId): self
    {
        return new self($deviceId, $signedInAt, $currentDeviceId);
    }

    /**
     * Odhlášení ze schválené karty `sign_out_device`: vstup i podepsaná zpráva jsou z téhož návrhu, zvenku zprávu souhlasu
     * předat nejde. Aktuální zařízení určí až ověřený podpis ({@see self::handle()}).
     */
    public static function fromApproved(ApprovedCommand $command): self
    {
        /** @var array{device_id: string, signed_in_at: string} $input */
        $input = $command->input;

        return new self($input['device_id'], $input['signed_in_at'], null, $command->signedMessage());
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        self::assertNotCurrent($this->deviceId, $this->approvedMessage === null ? $this->currentDeviceId : $context->signedBy?->deviceId);
        $signedInAt = OwnDevices::signedInAt($this->deviceId);
        if ($signedInAt !== null && $signedInAt !== $this->signedInAt && $this->approvedMessage !== null) {
            // Karta by jinak skončila „schválená“, i když zařízení zůstalo přihlášené (u ztraceného telefonu klamné).
            throw new Rejection(self::SIGNED_IN_AGAIN, 'Na zařízení se mezitím někdo znovu přihlásil, takže zůstalo přihlášené.');
        }
        if ($signedInAt !== $this->signedInAt) {
            return ['signed_out' => false];
        }

        return (new SignOutDevice($this->deviceId))->handle($context);
    }

    /**
     * Zařízení `$current`, ze kterého uživatel právě jedná (požadavek, podpis souhlasu, zpráva tahu Báry), se touto cestou
     * neodhlašuje ({@see self::CURRENT_DEVICE}). Jedna definice pro akci i pro návrh karty (#1633).
     *
     * @throws Rejection
     */
    public static function assertNotCurrent(string $deviceId, ?string $current): void
    {
        if ($deviceId === $current) {
            throw new Rejection(self::CURRENT_DEVICE, 'Tohle zařízení se odhlašuje obyčejným odhlášením.');
        }
    }

    /** Ze schválené karty je to zpráva souhlasu s kartou. */
    public function signedMessage(Actor $actor): string
    {
        if ($this->approvedMessage !== null) {
            return $this->approvedMessage;
        }

        return CanonicalJson::encode([
            'action' => 'sign_out_device',
            'user_id' => strtolower($actor->id ?? ''),
            'device_id' => strtolower($this->deviceId),
            'signed_in_at' => $this->signedInAt,
        ]);
    }
}
