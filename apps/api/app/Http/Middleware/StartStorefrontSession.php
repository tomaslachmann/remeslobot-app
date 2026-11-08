<?php

namespace App\Http\Middleware;

use Illuminate\Contracts\Cookie\QueueingFactory;
use Illuminate\Http\Request;
use Illuminate\Session\CookieSessionHandler;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\Store;

/**
 * Výloha používá session v šifrované a podepsané cookie Laravelu. Zákazník se vrací po dnech,
 * proto má relace vlastní životnost nezávislou na `SESSION_LIFETIME`.
 */
final class StartStorefrontSession extends StartSession
{
    /** Stejný prohlížeč pokračuje ve stejné místnosti 30 dní od poslední návštěvy. */
    public const int LIFETIME_MINUTES = 60 * 24 * 30;

    public function getSession(Request $request): Store
    {
        /** @var Store $driver */
        $driver = $this->manager->driver('cookie');
        $session = clone $driver;
        /** @var QueueingFactory $cookies */
        $cookies = $this->manager->getContainer()->make('cookie');
        $session->setHandler(new CookieSessionHandler($cookies, self::LIFETIME_MINUTES));
        $id = $request->cookies->get($session->getName());
        $session->setId(is_string($id) ? $id : null);

        return $session;
    }

    /** @param  Request  $request */
    protected function saveSession($request): void
    {
        if (! $request->isPrecognitive()) {
            $request->session()->save();
        }
    }

    protected function getSessionLifetimeInSeconds(): int
    {
        return self::LIFETIME_MINUTES * 60;
    }
}
