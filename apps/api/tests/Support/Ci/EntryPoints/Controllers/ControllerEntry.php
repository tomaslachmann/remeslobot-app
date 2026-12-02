<?php

namespace Tests\Support\Ci\EntryPoints\Controllers;

use Tests\Support\Ci\EntryPoints\EntryPoint;
use Tests\Support\Ci\RouteUsage;

/** Kontroler: test volá adresu z rout, kterou obsluhuje (`"/api/companies/{$id}/proposals"`, {@see RouteUsage}). */
final readonly class ControllerEntry implements EntryPoint
{
    private const string CONTROLLERS = 'app/Http/Controllers/';

    public function __construct(private RouteUsage $routes) {}

    public function keys(string $path, array $declared, array $strings): array
    {
        return str_starts_with($path, self::CONTROLLERS) && $declared !== [] ? $this->routes->segmentsFor($declared[0]) : [];
    }

    public function called(string $literal): array
    {
        return RouteUsage::segmentsCalled($literal);
    }
}
