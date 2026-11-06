<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Company\Profile\TradesmanProfile;

/**
 * Název firmy ve vrstvě 4 kontextu jako jeden řádek (#585): projde stejným čištěním jako obor
 * a region ({@see TradesmanProfile::clean()}), takže odřádkování ani řídicí znaky v názvu nepřidají
 * do kontextu vlastní řádek. Sdílí ho tah i diktát; uložený název se nemění.
 */
final class CompanyLine
{
    public static function of(string $name): string
    {
        return 'Firma: '.(TradesmanProfile::clean($name) ?? '');
    }
}
