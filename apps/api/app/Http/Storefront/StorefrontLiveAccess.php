<?php

namespace App\Http\Storefront;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;

/**
 * Kdo má živý kanál výlohy (#24): relace, která firmě napsala zprávu. Kdo jen kouká, PHP
 * dotazováním nezatěžuje; karta otevřená před první zprávou kanál dostane až po obnovení.
 */
final class StorefrontLiveAccess
{
    private const string SESSION = 'storefront_live';

    public static function open(Request $request, string $companyId): void
    {
        $request->session()->put(self::SESSION.'.'.$companyId, true);
    }

    public static function isOpen(Request $request, string $companyId): bool
    {
        return $request->session()->get(self::SESSION.'.'.$companyId) === true;
    }

    public static function isOpenAnywhere(Request $request): bool
    {
        return $request->session()->has(self::SESSION);
    }

    /**
     * Stabilní neprůhledný klíč relace pro stropy. Hodnota cookie se při každé odpovědi šifruje
     * znovu, takže z ní gateway relaci nepozná; ID relace zase nesmí opustit Laravel.
     */
    public static function sessionKey(Request $request): string
    {
        return hash_hmac('sha256', 'storefront-live:'.$request->session()->getId(), Config::string('app.key'));
    }
}
