<?php

namespace App\Domain\Routing;

/** Výsledek výpočtu trasy autem. Čas a vzdálenost jsou jen u {@see RouteStatus::Found}. */
final readonly class DrivingRoute
{
    private function __construct(
        public RouteStatus $status,
        public ?int $durationSeconds,
        public ?int $distanceMeters,
    ) {}

    public static function found(int $durationSeconds, int $distanceMeters): self
    {
        return new self(RouteStatus::Found, $durationSeconds, $distanceMeters);
    }

    public static function outsideCoverage(): self
    {
        return new self(RouteStatus::OutsideCoverage, null, null);
    }

    public static function noRoute(): self
    {
        return new self(RouteStatus::NoRoute, null, null);
    }

    public static function unavailable(): self
    {
        return new self(RouteStatus::Unavailable, null, null);
    }
}
