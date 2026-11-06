<?php

namespace App\Support\Database;

use RuntimeException;

/** Hodnota obsahuje znak, který PostgreSQL jsonb neumí uložit. */
final class NulInJsonb extends RuntimeException
{
    public const string CODE = 'invalid_input';

    public const string REASON = 'Text obsahuje nepovolený nulový znak (NUL).';
}
