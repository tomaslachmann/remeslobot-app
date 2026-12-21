<?php

namespace App\Http\Controllers\Calendar;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Druh detailu bloku rozhovoru. Registr je směrování GET pod middlewarem firmy. */
interface CalendarDetail
{
    public function __invoke(Request $request, string $company): JsonResponse;
}
