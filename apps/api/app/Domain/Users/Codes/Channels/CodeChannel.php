<?php

namespace App\Domain\Users\Codes\Channels;

use App\Domain\Users\SignIn\SignInRejected;
use App\Domain\Users\UsersServiceProvider;
use App\Support\Codes\DailyCap;
use App\Support\Registry\Named;

/**
 * Kanál, kterým jde ověřovací kód (#13, #210): modul v podsložce `Channels` registrovaný pod
 * {@see UsersServiceProvider::CODE_CHANNELS}. Dodá tvar adresy, odeslání a stropy; platnost, odstup, zámky a zápis
 * kódu jsou pro všechny kanály společné.
 */
interface CodeChannel extends Named
{
    /**
     * Adresa v jednom zápisu, ať různé zápisy sdílí kód i zámek.
     *
     * @throws SignInRejected neplatná adresa
     */
    public function normalize(string $address): string;

    /**
     * Jde na adresu kód poslat? Ptá se před zápisem kódu i zápočtem do stropů.
     *
     * @param  string  $address  adresa z {@see self::normalize()}
     *
     * @throws SignInRejected kód sem neposíláme
     */
    public function assertReachable(string $address): void;

    /**
     * Odešle kód. Odmítnutí znamená, že kód jistě neodešel: volající ho zruší a nový jde poslat hned.
     *
     * @param  string  $address  adresa z {@see self::normalize()}
     *
     * @throws SignInRejected kód neodešel
     */
    public function send(string $address, string $code): void;

    /** Globální denní strop kódů kanálu pro celou platformu. */
    public function dailyCap(): DailyCap;

    /** Odmítnutí, když adresa vyčerpala své kódy na den. */
    public function addressLimitReached(int $retryAfter): SignInRejected;
}
