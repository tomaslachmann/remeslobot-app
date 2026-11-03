<?php

namespace App\Domain\Rooms\Outbound\Windows;

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;
use App\Support\Time\WorkingHours;

/**
 * Okno, ve kterém smí zahajovaná zpráva odejít, podle obsahu zprávy: modul v podsložce
 * `Windows/<Okno>` registrovaný pod {@see RoomsServiceProvider::WINDOWS}. Jméno je uložené ke
 * zprávě (`room_messages.send_window`). Pevnou zeď 22:00–06:00 přidá vždy {@see QuietHours},
 * okno ji obejít nemůže.
 */
interface MessageWindow extends Named
{
    /** Týdenní okno firmy z aktivního kontextu; prázdné = zahajování je vypnuté. */
    public function of(Company $company): WorkingHours;

    /**
     * Širší okno, které by řemeslník mohl dovolit, s otázkou na něj; `null`, když se není nač
     * ptát (okno je plné, nebo řemeslník už odpověděl). Zařazení i převzetí se zeptají hned při
     * zdržení ({@see WindowQuestion}), jen když zprávu do platnosti nepustí právě tohle okno a
     * širší by ji pustilo.
     */
    public function wider(Company $company): ?Widening;
}
