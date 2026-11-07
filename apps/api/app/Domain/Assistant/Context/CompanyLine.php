<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Company\Profile\TradesmanProfile;

/**
 * Název firmy ve vrstvě 4 kontextu jako jeden řádek (#585): projde stejným čištěním jako obor
 * a region ({@see TradesmanProfile::clean()}), takže odřádkování ani řídicí znaky v názvu nepřidají
 * do kontextu vlastní řádek. Název, ze kterého po čištění nic nezbude, se vynechá jako chybějící
 * obor nebo region. Sdílí ho tah i diktát; uložený název se nemění.
 */
final class CompanyLine
{
    /** @return list<string> jeden řádek, nebo žádný */
    public static function lines(string $name): array
    {
        $clean = TradesmanProfile::clean($name);

        return $clean === null ? [] : ["Firma: {$clean}"];
    }
}
