<?php

namespace Tests\Support\Queue;

use App\Support\Queue\QueueWorkers;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\Attributes\Timeout;
use LogicException;
use ReflectionClass;
use Symfony\Component\Finder\Finder;

/**
 * Timeouty, které si joby určují samy (`#[Timeout]` nebo vlastnost `$timeout`), proti
 * `retry_after` fronty. Job bez vlastního timeoutu dostane timeout svého workeru, který
 * hlídá {@see QueueWorkers::worker()}. Timeout 0 znamená „bez limitu“, takže je porušením.
 *
 * Co test neodhalí: timeout nastavený až v konstruktoru nebo za běhu (`$this->timeout = …`)
 * a `#[Timeout]` zděděný z rodiče (atribut se čte jen na třídě samotné). Joby proto timeout
 * určují atributem nebo výchozí hodnotou vlastnosti přímo na své třídě, nebo vůbec.
 */
final class JobTimeouts
{
    /** @return list<class-string<ShouldQueue>> joby aplikace v `app/` */
    public static function applicationJobs(): array
    {
        $jobs = [];
        foreach (Finder::create()->files()->in(app_path())->name('*.php') as $file) {
            $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
            if (class_exists($class) && is_subclass_of($class, ShouldQueue::class) && ! (new ReflectionClass($class))->isAbstract()) {
                $jobs[] = $class;
            }
        }

        return $jobs;
    }

    /**
     * @param  list<class-string>  $jobs
     * @return array<class-string, string> job => proč ho fronta může pustit podruhé
     */
    public static function violations(array $jobs): array
    {
        $violations = [];
        foreach ($jobs as $job) {
            $timeout = self::declared($job);
            if ($timeout === null) {
                continue;
            }
            if ($timeout === 0) {
                $violations[$job] = "{$job} má timeout 0 (bez limitu); fronta by ho po retry_after pustila znovu vedle běžícího.";

                continue;
            }
            try {
                app(QueueWorkers::class)->assertFits($timeout, $job);
            } catch (LogicException $e) {
                $violations[$job] = $e->getMessage();
            }
        }

        return $violations;
    }

    /** @param  class-string  $job */
    private static function declared(string $job): ?int
    {
        $class = new ReflectionClass($job);
        $attribute = $class->getAttributes(Timeout::class)[0] ?? null;
        if ($attribute !== null) {
            return $attribute->newInstance()->timeout;
        }

        $default = $class->hasProperty('timeout') ? $class->getProperty('timeout')->getDefaultValue() : null;

        return is_int($default) ? $default : null;
    }
}
