<?php

namespace App\Domain\Users\Methods\Apple;

use App\Domain\Users\Erasure\FollowUps\ErasureFollowUp;
use Illuminate\Support\Facades\Crypt;
use RuntimeException;

/**
 * Po výmazu účtu zruší přihlášení u Applu (#1627), jak Apple u smazaného účtu žádá. Údaj kroku je zašifrovaný token
 * z {@see KeepAppleToken}; účet, který ho nemá, krok nemá.
 */
final readonly class RevokeAppleSignIn implements ErasureFollowUp
{
    public function __construct(private AppleTokens $tokens) {}

    public function name(): string
    {
        return 'apple_token';
    }

    public function complete(string $payload): void
    {
        $sealed = json_decode(Crypt::decryptString($payload), true);
        if (! is_array($sealed) || ! is_string($sealed['client_id'] ?? null) || ! is_string($sealed['token'] ?? null)) {
            throw new RuntimeException('Uložený token přihlášení přes Apple nejde přečíst.');
        }
        $this->tokens->revoke($sealed['client_id'], $sealed['token']);
    }
}
