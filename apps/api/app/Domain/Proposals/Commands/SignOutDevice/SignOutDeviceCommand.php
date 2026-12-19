<?php

namespace App\Domain\Proposals\Commands\SignOutDevice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\ComposesText;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Users\Actions\SignOutOtherDevice;
use App\Domain\Users\Devices\OwnDevices;
use App\Support\Tenancy\UserContext;
use App\Support\Time\SpokenTime;
use Carbon\CarbonImmutable;
use Carbon\Exceptions\InvalidFormatException;

/**
 * Karta „Odhlásit zařízení …?“ (#1633, story #82 UC-5, „ztratil jsem starý iPhone“): jiné zařízení řemeslníka odhlásí až
 * jeho souhlas s podpisem zařízení, stejnou akcí jako odhlášení z Účtu ({@see SignOutOtherDevice}, #515): jde o identitu,
 * proto vždy podpis. Zařízení patří uživateli, ne firmě, takže příkaz běží za člena, který souhlasil (`Actor::user`); karta
 * je v jeho rozhovoru a zodpovědět ji smí jen on. Zařízení, ze kterého souhlas podepíše, tudy odhlásit nejde (`current_device`).
 *
 * Vstup je zařízení, jeho poslední přihlášení a platforma, jak je vrací seznam zařízení ({@see OwnDevices}); text karty
 * je z nich složený. Po novém přihlášení na zařízení (jiné `signed_in_at`) karta nevznikne a schválená nic nezmění.
 */
final readonly class SignOutDeviceCommand implements ComposesText, LabelsKind
{
    public const string NAME = 'sign_out_device';

    /** Zařízení uživatel nemá: už je odhlášené, nebo se na něm mezitím přihlásil znovu. */
    public const string SIGNED_OUT = 'device_signed_out';

    private const array FIELDS = ['device_id', 'signed_in_at', 'platform'];

    public function __construct(private Actions $actions) {}

    /**
     * Vstup karty pro zařízení ze seznamu zařízení uživatele.
     *
     * @param  array{id: string, platform: string, signed_in_at: string}  $device
     * @return array{device_id: string, signed_in_at: string, platform: string}
     */
    public static function input(array $device): array
    {
        return ['device_id' => $device['id'], 'signed_in_at' => $device['signed_in_at'], 'platform' => $device['platform']];
    }

    /**
     * Zařízení `$deviceId` uživatele `$userId` ze seznamu jeho zařízení, nebo `null`, když ho nemá.
     *
     * @return array{id: string, platform: string, signed_in_at: string, last_used_at: string|null, current: bool}|null
     */
    public static function device(string $userId, string $deviceId): ?array
    {
        $devices = UserContext::run($userId, fn (): array => OwnDevices::all(null));

        return array_values(array_filter($devices, fn (array $device): bool => $device['id'] === strtolower($deviceId)))[0] ?? null;
    }

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'odhlášení zařízení';
    }

    /** „Odhlásit zařízení iPhone přihlášené v pondělí 14. prosince v 8:30? …“; platforma bez názvu se vynechá. */
    public function text(array $input): ?string
    {
        try {
            PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');
            $signedInAt = CarbonImmutable::parse(PayloadFields::text($input, 'signed_in_at', 'invalid_payload'));
        } catch (Rejection|InvalidFormatException) {
            return null;
        }
        $platform = OwnDevices::platformName(is_string($input['platform']) ? $input['platform'] : '');

        return sprintf(
            'Odhlásit zařízení%s přihlášené %s? Přestane na něm platit přihlášení i podpis, dokud se na něm znovu nepřihlásíš.',
            $platform === null ? '' : ' '.$platform,
            SpokenTime::on($signedInAt, Company::current()->timezone),
        );
    }

    /** @throws Rejection neplatný vstup, karta mimo rozhovor řemeslníka, {@see self::SIGNED_OUT} */
    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, self::FIELDS, [], 'invalid_payload');
        if ($subject->type !== ConversationSubject::NAME) {
            throw new Rejection('invalid_subject', 'Odhlášení zařízení patří do rozhovoru řemeslníka.');
        }
        $device = self::device($subject->id, PayloadFields::text($input, 'device_id', 'invalid_payload'));
        if ($device === null || $device['signed_in_at'] !== $input['signed_in_at'] || $device['platform'] !== $input['platform']) {
            throw new Rejection(self::SIGNED_OUT, 'Takové přihlášené zařízení řemeslník nemá: už je odhlášené, nebo se na něm mezitím přihlásil znovu.');
        }
    }

    public function requiresSignature(): bool
    {
        return true;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::user($command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        return $this->actions->run($actor, SignOutOtherDevice::fromApproved($command), $command->idempotencyKey, $command->signature);
    }
}
