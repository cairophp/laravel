<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use ArrayIterator;
use Cairo\Pool;
use ArrayObject;
use Closure;
use ReflectionClass;
use ReflectionFunction;
use ReflectionObject;
use SplObjectStorage;
use Throwable;
use UnitEnum;
use WeakMap;

/**
 * The objects a booted app is made of: what can be reached from the
 * container, and from the static properties of the classes that are loaded,
 * through properties, arrays and closures. Not a connection pool, nor what
 * only a pool holds: a pool is the thread's (Pools), and its connections are
 * each request's in turn.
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
        $cut = false;
        self::visit(self::statics(), $seen, $level, 5, $cut);
        self::walk($seen, $level, self::inside(...), 4, $cut);
        return array_values($seen);
    }

    /**
     * The objects that can be reached from $root without passing through
     * one of $known, $root first unless it is one: through properties,
     * arrays and closures, and through what PHP's own collections hold (a
     * WeakMap's keys and values, an SplObjectStorage, an ArrayObject), which
     * of() leaves out because a world shares them, and a closure's static
     * variables. Null where arrays inside arrays go deeper than it looks:
     * then what can be reached is not known.
     *
     * @param array<int, object> $known by spl_object_id()
     * @return ?list<object>
     */
    public static function beyond(object $root, array $known): ?array
    {
        if (isset($known[spl_object_id($root)])) {
            return [];
        }
        $seen = $known;
        $seen[spl_object_id($root)] = $root;
        $cut = false;
        self::walk($seen, [$root], self::held(...), 16, $cut);
        return $cut ? null : array_values(array_diff_key($seen, $known));
    }

    /**
     * @param array<int, object> $seen
     * @param list<object> $level
     * @param Closure(object): array<array-key, mixed> $inside
     * @param int $arrays how deep arrays inside arrays are looked into
     * @param bool $cut set where one went deeper
     */
    private static function walk(array &$seen, array $level, Closure $inside, int $arrays, bool &$cut): void
    {
        while ($level !== []) {
            $next = [];
            foreach ($level as $object) {
                self::visit($inside($object), $seen, $next, $arrays, $cut);
            }
            $level = $next;
        }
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

    /** @return array<array-key, mixed> what $object holds, with the contents of PHP's own collections */
    private static function held(object $object): array
    {
        $held = self::inside($object);
        if ($object instanceof Closure) {
            $held[] = (new ReflectionFunction($object))->getStaticVariables();
        } elseif ($object instanceof WeakMap) {
            foreach ($object as $key => $value) {
                $held[] = $key;
                $held[] = $value;
            }
        } elseif ($object instanceof SplObjectStorage) {
            $held[] = $object->__serialize();   // its objects and their data, without moving its iterator
        } elseif ($object instanceof ArrayObject || $object instanceof ArrayIterator) {
            $held[] = $object->getArrayCopy();
        }
        return $held;
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<int, object> $seen
     * @param list<object> $next
     */
    private static function visit(array $values, array &$seen, array &$next, int $arrays, bool &$cut): void
    {
        foreach ($values as $value) {
            if (is_array($value)) {
                if ($arrays > 0) {
                    self::visit($value, $seen, $next, $arrays - 1, $cut);
                } elseif ($value !== []) {
                    $cut = true;
                }
            } elseif (is_object($value) && !$value instanceof UnitEnum && !$value instanceof Pool && !isset($seen[$id = spl_object_id($value)])) {
                $seen[$id] = $value;
                $next[] = $value;
            }
        }
    }
}
