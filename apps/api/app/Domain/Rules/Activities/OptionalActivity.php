<?php

namespace App\Domain\Rules\Activities;

use App\Domain\Rules\Kinds\Activity\ActivityKind;
use App\Domain\Rules\RulesServiceProvider;
use App\Support\Registry\Named;

/**
 * Volitelná činnost (CONTEXT: Činnost, ADR 0051): věc, kterou Bára dělá sama od sebe a kterou řemeslník umí pojmenovat
 * a vypnout. Modul patří doméně, která činnost dělá, a registruje se pod {@see RulesServiceProvider::ACTIVITIES}; dohodu
 * o ní drží {@see ActivityKind} a před prací se na ni zeptá {@see Activities::enabled()}.
 */
interface OptionalActivity extends Named
{
    /**
     * Typ akce, kterou činnost dává něco ven; o ní rozhodují dohody její oblasti.
     *
     * @return class-string
     */
    public function action(): string;

    /** Kanonická věta dohody, která činnost zapíná, nebo vypíná. */
    public function sentence(bool $enabled): string;
}
