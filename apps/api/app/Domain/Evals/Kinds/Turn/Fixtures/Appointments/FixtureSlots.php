<?php

namespace App\Domain\Evals\Kinds\Turn\Fixtures\Appointments;

use App\Domain\Company\Company;
use App\Domain\Evals\Cases\Shape;
use App\Domain\Evals\Kinds\Turn\World\TurnWorld;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use RuntimeException;

/**
 * Čas termínu u zakázky ze seedu, jak ho píšou `fixtures.appointments` i `fixtures.holds`: `job` je pořadí zakázky
 * z `fixtures.jobs`, `at` čas relativně k běhu ve formátu PHP v pásmu firmy, `minutes` délka (výchozí 60).
 */
final class FixtureSlots
{
    /**
     * @return list<array{job: int, at: string, minutes: int}>
     */
    public static function parse(mixed $config, string $field): array
    {
        return array_map(function (mixed $value) use ($field): array {
            $slot = Shape::map($value, $field, ['job', 'at', 'minutes']);
            $at = Shape::string($slot['at'] ?? null, "{$field}.at");
            if (strtotime($at) === false) {
                throw new InvalidArgumentException("`{$field}.at` „{$at}“ není čas ve formátu PHP.");
            }

            return [
                'job' => Shape::int($slot['job'] ?? null, "{$field}.job", 0, 0) ?? 0,
                'at' => $at,
                'minutes' => Shape::int($slot['minutes'] ?? null, "{$field}.minutes", 1, 60) ?? 60,
            ];
        }, Shape::list($config, $field, allowEmpty: false));
    }

    /**
     * Zakázka ze seedu a čas termínu v pásmu firmy.
     *
     * @param  array{job: int, at: string, minutes: int}  $slot
     * @return array{string, TimeRange}
     */
    public static function resolve(TurnWorld $world, array $slot, string $field): array
    {
        $jobId = $world->seeds->id('jobs', $slot['job']) ?? throw new RuntimeException("`{$field}` odkazují na zakázku {$slot['job']}, kterou `fixtures.jobs` nezaložily.");
        $timezone = CompanyContext::run($world->companyId, fn () => Company::current()->timezone->name);
        $start = CarbonImmutable::parse($slot['at'], $timezone);

        return [$jobId, new TimeRange($start, $start->addMinutes($slot['minutes']))];
    }
}
