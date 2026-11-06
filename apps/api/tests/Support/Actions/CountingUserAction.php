<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\UserAction;

/** {@see Counter} pro uživatelského aktéra; počítá do téhož `Counter::$executed`. */
final class CountingUserAction extends Counter implements UserAction {}
