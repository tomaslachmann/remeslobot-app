<?php

namespace App\Domain\Users\Email;

use App\Domain\People\Identifiers\Email\EmailType;
use App\Domain\People\Identifiers\InvalidIdentifier;
use App\Domain\Users\SignIn\SignInRejected;

/** E-mail účtu z registrace (#210) stejnou normalizací jako identifikátory lidí. */
final class AccountEmail
{
    /** @throws SignInRejected neplatný e-mail */
    public static function normalize(string $email): string
    {
        try {
            return (new EmailType)->normalize($email);
        } catch (InvalidIdentifier) {
            throw SignInRejected::invalidEmail();
        }
    }
}
