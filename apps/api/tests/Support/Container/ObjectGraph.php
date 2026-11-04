<?php

namespace Tests\Support\Container;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

/**
 * Graf objektů dosažitelných z jednoho objektu přes jeho vlastnosti (i soukromé a zděděné)
 * a pole. Kontejner aplikace a closure se neprocházejí: služba, která drží kontejner a resolvuje
 * líně, scoped instanci nedrží. Pro testy, že singleton nedrží scoped službu (review #379 S7).
 */
final class ObjectGraph
{
    /**
     * Třídy objektů grafu `$root`, které jsou scoped službou kontejneru `$app` (instance má žít
     * jen do konce požadavku nebo jobu, `forgetScopedInstances`).
     *
     * @return list<class-string>
     */
    public static function scopedIn(object $root, Application $app): array
    {
        $scoped = self::scopedClasses($app);
        $found = array_filter(array_map(fn (object $object) => $object::class, self::of($root)), fn (string $class) => in_array($class, $scoped, true));

        return array_values(array_unique($found));
    }

    /** @return list<object> */
    public static function of(object $root): array
    {
        $seen = [];
        $stack = [$root];

        while ($stack !== []) {
            $object = array_pop($stack);
            if (isset($seen[spl_object_id($object)]) || $object instanceof Container || $object instanceof Closure) {
                continue;
            }
            $seen[spl_object_id($object)] = $object;
            self::push(self::values($object), $stack);
        }

        return array_values($seen);
    }

    /**
     * Třídy scoped služeb kontejneru (`$app->scoped(…)`).
     *
     * @return list<class-string>
     */
    public static function scopedClasses(Application $app): array
    {
        /** @var list<string> $abstracts */
        $abstracts = (new ReflectionProperty(Container::class, 'scopedInstances'))->getValue($app);
        $classes = [];

        foreach ($abstracts as $abstract) {
            try {
                $classes[] = $app->make($abstract)::class;
            } catch (Throwable) {
                // Službu nejde v testu sestavit; aspoň její jméno, když je to třída.
                if (class_exists($abstract)) {
                    $classes[] = $abstract;
                }
            }
        }

        return array_values(array_unique($classes));
    }

    /** @return list<mixed> */
    private static function values(object $object): array
    {
        $values = [];

        for ($class = new ReflectionClass($object); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                if (! $property->isStatic() && $property->isInitialized($object)) {
                    $values[] = $property->getValue($object);
                }
            }
        }

        return $values;
    }

    /**
     * @param  list<mixed>|array<mixed>  $values
     * @param  list<object>  $stack
     */
    private static function push(array $values, array &$stack): void
    {
        foreach ($values as $value) {
            if (is_object($value)) {
                $stack[] = $value;
            } elseif (is_array($value)) {
                self::push($value, $stack);
            }
        }
    }
}
