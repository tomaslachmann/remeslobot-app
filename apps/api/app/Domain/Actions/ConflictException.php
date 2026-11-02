<?php

namespace App\Domain\Actions;

use RuntimeException;

/**
 * Agregát se mezitím změnil: příkaz nesl starší verzi (ADR 0038).
 */
final class ConflictException extends RuntimeException {}
