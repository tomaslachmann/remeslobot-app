<?php

namespace App\Domain\Subscriptions\Gateways;

use App\Support\Registry\Named;
use UnexpectedValueException;

/**
 * Port plateb předplatného (#319, šev 1): poskytovatel plateb jako modul v registru
 * {@see PaymentGateways}. Jádro zná jen tohle rozhraní a {@see PeriodPayment}; tvar webhooku,
 * hlavičky i způsob podpisu poskytovatele zná jen jeho adaptér. Čísla karet ani jiné platební
 * údaje přes port nejdou a nikde se neukládají.
 */
interface PaymentGateway extends Named
{
    /**
     * Platí podpis poskytovatele nad syrovým tělem webhooku? Bez nastaveného tajemství neprojde nic.
     *
     * @param  array<string, string>  $headers  hlavičky požadavku, jména malými písmeny
     */
    public function signed(string $body, array $headers): bool;

    /**
     * Přijatá platba období z těla webhooku s ověřeným podpisem ({@see signed()}); `null`, když
     * webhook přijatou platbou období není (jiná událost poskytovatele).
     *
     * @throws UnexpectedValueException když platbu poskytovatel přijal, ale z těla ji přečíst nejde: peníze
     *                                  odešly, takže to musí vidět člověk
     */
    public function periodPayment(string $body): ?PeriodPayment;

    /**
     * Neprošlá platba období z těla webhooku s ověřeným podpisem (#320); `null`, když webhook neprošlou
     * platbou období není.
     *
     * @throws UnexpectedValueException když platba neprošla, ale z těla ji přečíst nejde
     */
    public function failedPayment(string $body): ?FailedPayment;
}
