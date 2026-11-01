<?php

namespace App\Domain\Actions;

use RuntimeException;

/**
 * Klíč už patří jinému příkazu, nebo se stejný příkaz právě provádí.
 */
final class IdempotencyKeyConflict extends RuntimeException {}
