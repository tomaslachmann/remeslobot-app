<?php

namespace App\Domain\Actions;

/** Akce, která sama vytváří firmu s ID vlastníka; ostatní akce ji musí mít předem. */
interface CreatesCompany extends Action {}
