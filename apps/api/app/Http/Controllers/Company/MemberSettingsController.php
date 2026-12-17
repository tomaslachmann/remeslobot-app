<?php

namespace App\Http\Controllers\Company;

use App\Domain\Calendar\InvalidCalendarSettings;
use App\Domain\Company\Company;
use App\Domain\Company\Settings\MemberSettings;
use App\Http\Controllers\Controller;
use App\Http\Resources\Company\MemberSettingsResource;
use App\Support\Tenancy\UserContext;

final class MemberSettingsController extends Controller
{
    /**
     * Nastavení pro obrazovku Nastavení (#1648): obor, region, pracovní doba firmy i člena a výchozí místo člena.
     *
     * Jen čtení, jen vlastní firma a vlastní člen: cizí firma je 404, cizí výchozí místo ani pracovní doba se
     * nevrátí. Čte každý uživatel firmy (role se nerozlišují). Jméno a hlas Báry dodá #457, oslovení a tykání
     * #1646; zápisy jdou jen přes Báru.
     *
     * @throws InvalidCalendarSettings
     */
    public function __invoke(MemberSettings $settings): MemberSettingsResource
    {
        return new MemberSettingsResource($settings->of(Company::current(), UserContext::active()));
    }
}
