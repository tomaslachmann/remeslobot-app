<?php

namespace App\Support\Database;

use RuntimeException;

/** Hodnota obsahuje znak, který PostgreSQL jsonb neumí uložit. */
final class NulInJsonb extends RuntimeException {}
