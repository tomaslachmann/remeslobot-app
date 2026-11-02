<?php

namespace App\Domain\Actions;

use RuntimeException;

/**
 * Příkaz je v konfliktu se stavem agregátu: ten se mezitím změnil a příkaz nesl starší
 * verzi (ADR 0038), nebo by příkaz převzal něco, co patří jinému agregátu (identifikátor
 * jiného člověka). `Actions::run` ho vrátí jako {@see Outcome::Conflict} s důvodem.
 */
final class ConflictException extends RuntimeException {}
