<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Closure;
use ReflectionClass;
use ReflectionFunction;
use ReflectionObject;
use Throwable;
use UnitEnum;

/**
 * The objects a booted app is made of: what can be reached from the
 * container, and from the static properties of the classes that are loaded,
 * through properties, arrays and closures.
 */
final class ObjectGraph
{
    /**
     * Every object that can be reached from $root or from a static property.
     * All of them, because a part does not work: an object that is kept
     * apart for each request while one it works with is not leaves the two
     * out of step.
     *
     * @return list<object> $root first
     */
    public static function of(object $root): array
    {
        $seen = [spl_object_id($root) => $root];
        $level = [$root];
        self::visit(self::statics(), $seen, $level, 5);
        while ($level !== []) {
            $next = [];
            foreach ($level as $object) {
                self::visit(self::inside($object), $seen, $next, 4);
            }
            $level = $next;
        }
        return array_values($seen);
    }

    /**
     * What of $objects stays one for all requests, because it is not a
     * declared property: the contents of PHP's own collections (an
     * ArrayObject, a WeakMap) and properties that were added to an object.
     *
     * @param list<object> $objects
     * @return array<string, int> what it is => how many
     */
    public static function shared(array $objects): array
    {
        $shared = [];
        foreach ($objects as $object) {
            $class = new ReflectionObject($object);
            if ($class->isInternal()) {
                if (($object instanceof \Countable || $object instanceof \Traversable) && count((array) $object) + (int) ($object instanceof \Countable ? count($object) : 0) > 0) {
                    $shared['the contents of a ' . $object::class] = ($shared['the contents of a ' . $object::class] ?? 0) + 1;
                }
                continue;
            }
            foreach ($class->getProperties() as $property) {
                if (!$property->isDefault()) {
                    $shared['properties added to a ' . $object::class] = ($shared['properties added to a ' . $object::class] ?? 0) + 1;
                    break;
                }
            }
        }
        ksort($shared);
        return $shared;
    }

    /** @return list<array<string, mixed>> the static properties of each class of the app that is loaded */
    private static function statics(): array
    {
        $statics = [];
        foreach (get_declared_classes() as $name) {
            $class = new ReflectionClass($name);
            if (!$class->isUserDefined() || str_starts_with($name, 'Cairo\\')) {
                continue;
            }
            try {
                $statics[] = $class->getStaticProperties();
            } catch (Throwable) {
                // A declared value that cannot be evaluated yet (it names a class that is not there).
            }
        }
        return $statics;
    }

    /** @return array<array-key, mixed> what $object holds */
    private static function inside(object $object): array
    {
        if (!$object instanceof Closure) {
            return (array) $object;
        }
        $closure = new ReflectionFunction($object);
        return [$closure->getClosureThis(), ...array_values($closure->getClosureUsedVariables())];
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<int, object> $seen
     * @param list<object> $next
     */
    private static function visit(array $values, array &$seen, array &$next, int $arrays): void
    {
        foreach ($values as $value) {
            if (is_array($value) && $arrays > 0) {
                self::visit($value, $seen, $next, $arrays - 1);
            } elseif (is_object($value) && !$value instanceof UnitEnum && !isset($seen[$id = spl_object_id($value)])) {
                $seen[$id] = $value;
                $next[] = $value;
            }
        }
    }
}
