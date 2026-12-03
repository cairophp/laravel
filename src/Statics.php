<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Cairo\RequestLocal;
use Closure;
use ReflectionClass;
use Throwable;

/**
 * The static properties of the classes a booted app has loaded, as values
 * of a copy of the app (AppCopy). Each is registered with
 * Cairo\RequestLocal, so a request has its own value of it while others run
 * on the thread; a copy's values are put in when a request begins on it and
 * taken out when the request ends, so a copy that is used again finds what
 * its last request left, as a worker process does.
 *
 * The statics of a class that loads later are not covered: Cairo takes
 * request-local statics before the server starts only. They are one for
 * the thread.
 */
final class Statics
{
    /** @var list<array{Closure, Closure, list<string>}> by class: reads its statics, writes them, their names */
    private array $classes = [];

    /** @var list<list<mixed>> the values at boot, by class */
    private array $boot = [];

    /** @var array<class-string, true> */
    public readonly array $covered;

    /** How many statics a copy has its own value of. */
    public readonly int $count;

    public function __construct()
    {
        $count = 0;
        $covered = [];
        foreach (get_declared_classes() as $name) {
            $class = new ReflectionClass($name);
            if (!$class->isUserDefined() || AppCopy::runtime($name)) {
                continue;
            }
            $covered[$name] = true;
            $names = self::declared($class);
            if ($names === []) {
                continue;
            }
            RequestLocal::register($name, ...$names);
            $read = Closure::bind(static function (array $names): array {
                $values = [];
                foreach ($names as $property) {
                    $values[] = static::$$property;
                }
                return $values;
            }, null, $name);
            $write = Closure::bind(static function (array $names, array $values): void {
                foreach ($names as $i => $property) {
                    static::$$property = $values[$i];
                }
            }, null, $name);
            $this->classes[] = [$read, $write, $names];
            $this->boot[] = $read($names);
            $count += count($names);
        }
        $this->covered = $covered;
        $this->count = $count;
    }

    /**
     * The statics of a new copy: what boot left, naming the copy's objects.
     *
     * @param array<int, object> $map AppCopy::make()
     * @return list<list<mixed>>
     */
    public function of(array $map): array
    {
        $values = [];
        foreach ($this->boot as $i => $boot) {
            $values[$i] = AppCopy::mapped($boot, $map);
        }
        return $values;
    }

    /** @param list<list<mixed>> $values of(), or what save() returned */
    public function restore(array $values): void
    {
        foreach ($this->classes as $i => [, $write, $names]) {
            $write($names, $values[$i]);
        }
    }

    /** @return list<list<mixed>> */
    public function save(): array
    {
        $values = [];
        foreach ($this->classes as $i => [$read, , $names]) {
            $values[$i] = $read($names);
        }
        return $values;
    }

    /** @return list<string> the static properties $class declares itself and that have a value */
    private static function declared(ReflectionClass $class): array
    {
        $names = [];
        foreach ($class->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
            try {
                if ($property->getDeclaringClass()->getName() === $class->getName() && $property->isInitialized()) {
                    $names[] = $property->getName();
                }
            } catch (Throwable) {
                // A declared value that cannot be evaluated yet (it names a class that is not there).
            }
        }
        return $names;
    }
}
