<?php

namespace App\Domain\Rules\Preview;

use App\Domain\Rules\Authorization\Crossing;
use App\Domain\Rules\RuleInEffect;

/** Střet, o kterém rozhoduje řemeslník na kartě dohod ({@see AgreementPreview::$crossings}). */
final readonly class PreviewedCrossing
{
    /**
     * @param  array{string, string}  $between  dohody střetu, jak je zná karta: pořadí její části, nebo ID platné verze
     * @param  array{RuleInEffect, RuleInEffect}  $agreements  tytéž dohody ve stejném pořadí; první je vždycky z karty
     * @param  bool|null  $acts  odpověď: „jednej sama“, „ptej se dál“; `null`, dokud ji neřekl
     */
    public function __construct(public array $between, public array $agreements, public Crossing $crossing, public ?bool $acts) {}
}
