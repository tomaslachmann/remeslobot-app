<?php

namespace App\Domain\Actions\Internal;

use LogicException;

/** Identifikátory účtu a klíče nepatří do firemního záznamu příkazu. */
final class AccountInputGuard
{
    private const array FIELDS = [
        'useremail', 'accountemail', 'loginemail', 'userphone', 'accountphone',
        'pushtoken', 'devicetoken', 'accesstoken', 'refreshtoken', 'idtoken',
        'signingpublickey', 'signingprivatekey', 'privatekey', 'publickey',
        'applesubject', 'googlesubject',
    ];

    /** @param array<array-key, mixed> $input */
    public static function check(array $input, bool $account = false): void
    {
        foreach ($input as $key => $value) {
            $field = is_string($key) ? strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $key)) : '';
            if (in_array($field, self::FIELDS, true) || ($account && in_array($field, ['email', 'phone', 'token', 'key'], true))) {
                throw new LogicException('Osobní údaje účtu a přihlašovací klíče nepatří do firemní akce.');
            }
            if (is_array($value)) {
                self::check($value, $account || in_array($field, ['user', 'account', 'identity', 'device'], true));
            }
        }
    }
}
