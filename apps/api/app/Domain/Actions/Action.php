<?php

namespace App\Domain\Actions;

/**
 * Doménová akce: jediný způsob, jak zapsat data firmy (ADR 0035).
 *
 * Akce nese vstup ve vlastnostech a provede se jen přes `Actions::run`. Vrací data
 * výsledku, která se uloží k záznamu příkazu a vrátí i při opakovaném volání se
 * stejným klíčem.
 */
interface Action
{
    /**
     * @return array<string, mixed>
     *
     * @throws Rejection odmítnutí, které `Actions::run` vrátí jako výsledek
     */
    public function handle(ActionContext $context): array;
}
