<?php

namespace App\Domain\Users;

use App\Domain\Users\SignIn\SignInRejected;
use Illuminate\Support\Str;

/** Zařízení, ze kterého se uživatel přihlašuje; ID (UUID) vygeneruje telefon. */
final readonly class DeviceInfo
{
    public string $id;

    public Platform $platform;

    /** @throws SignInRejected neplatné ID nebo platforma */
    public function __construct(string $id, string $platform)
    {
        $this->id = Str::isUuid($id) ? strtolower($id) : throw SignInRejected::invalidDevice();
        $this->platform = Platform::tryFrom($platform) ?? throw SignInRejected::invalidDevice();
    }
}
