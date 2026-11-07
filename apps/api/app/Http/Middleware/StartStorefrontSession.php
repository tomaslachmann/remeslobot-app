<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\Store;

/** Výloha používá session v šifrované a podepsané cookie Laravelu. */
final class StartStorefrontSession extends StartSession
{
    public function getSession(Request $request): Store
    {
        /** @var Store $driver */
        $driver = $this->manager->driver('cookie');
        $session = clone $driver;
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
}
