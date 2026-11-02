<?php

namespace Tests\Support\Actions;

use App\Domain\Actions\UserAction;
use Tests\Support\Akce\Pocitadlo;

/** {@see Pocitadlo} pro uživatelského aktéra; počítá do téhož `Pocitadlo::$provedeno`. */
final class CountingUserAction extends Pocitadlo implements UserAction {}
