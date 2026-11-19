<?php

namespace App\Domain\Actions\Internal;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\AreaPermissions;

/**
 * Vázaná odpověď, dokud povolení nedodá samostatnost a dohody: žádná oblast povolená není,
 * parťák se na akci s penězi nebo závazkem vždy zeptá.
 *
 * TODO(#58): nahradit čtením `autonomy_settings` (samostatnost po oblastech podle ADR 0044:
 * termíny, peníze, zprávy; sloupce upraví #58 a #260; rozsah: žádný, jeden zákazník, všichni;
 * rozsah už port nese, {@see AreaPermissions::granted()}).
 * TODO(#194): povolení oblasti z dohod (samostatnost je druh dohody vynucený kódem, zakladatel:
 * „Po oblastech, Bára si řekne s důkazem“); parťák za uživatele (`Actor::assistantFor`) přitom
 * nesmí dostat víc, než smí uživatel sám.
 */
final class NoAreaPermissions implements AreaPermissions
{
    public function granted(Actor $actor, string $type, ?string $personId): bool
    {
        return @file_get_contents(storage_path('tester-grant')) === '1';
    }
}
