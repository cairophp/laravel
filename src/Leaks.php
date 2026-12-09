<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use ArrayObject;
use Closure;
use Countable;
use DateTimeInterface;

/**
 * What the requests of a thread still share on their one app (SharedApp),
 * found by looking, outside every world, after a request. A world has its
 * own values for declared properties only, so what is no declared property
 * is one for all requests: a property that was added to an object, and
 * what one of PHP's own objects holds (an ArrayObject, an SplObjectStorage,
 * a WeakMap, a date). The check reports each of those that a request
 * changed, and a declared property of the booted app that changed, which
 * only code outside every world can do. A diagnostic: it reads every object
 * of the app at each check.
 */
final class Leaks
{
    private const ARRAYS = 3;

    /** @var list<object> */
    private array $objects;

    /** @var list<array<string, string>> by object: a print of each thing it holds */
    private array $prints = [];

    /** @var array<string, true> what was reported */
    private array $reported = [];

    /** @var array<int, string> by the id of an object: a property of the app that holds it */
    private array $holders = [];

    /** @param list<object> $graph the booted app (ObjectGraph::of()) */
    public function __construct(array $graph)
    {
        // Not Cairo's own objects (a pool): those are the thread's, and meant to be. Nor what
        // one of them keeps in PHP's own collections (a pool notes in a WeakMap which request
        // has which connection): that changes with every request, and is the pool's to change.
        $cairos = static fn (object $object): bool => str_starts_with($object::class, 'Cairo\\') && !str_starts_with($object::class, 'Cairo\\Laravel\\');
        $theirs = [];
        foreach ($graph as $object) {
            if (!$object instanceof Closure && $cairos($object)) {
                self::collections((array) $object, $theirs, 2);
            }
        }
        $this->objects = array_values(array_filter($graph, static fn (object $object): bool => !$object instanceof Closure
            && !$cairos($object) && !isset($theirs[spl_object_id($object)])));
        foreach ($this->objects as $i => $object) {
            $this->prints[$i] = self::prints($object);
            foreach ((array) $object as $property => $value) {
                $this->held($value, self::name($object, (string) $property), 2);
            }
        }
    }

    /**
     * The objects of PHP's own classes in $values, through $arrays levels of arrays.
     *
     * @param array<array-key, mixed> $values
     * @param array<int, true> $found by the id of an object
     */
    private static function collections(array $values, array &$found, int $arrays): void
    {
        foreach ($values as $value) {
            if (is_object($value) && !$value instanceof Closure && (new \ReflectionClass($value))->isInternal()) {
                $found[spl_object_id($value)] = true;
            } elseif (is_array($value) && $arrays > 0) {
                self::collections($value, $found, $arrays - 1);
            }
        }
    }

    /** Notes $holder for the objects in $value, through $arrays levels of arrays. */
    private function held(mixed $value, string $holder, int $arrays): void
    {
        if (is_object($value)) {
            $this->holders[spl_object_id($value)] ??= $holder;
        } elseif (is_array($value) && $arrays > 0) {
            foreach ($value as $item) {
                $this->held($item, $holder, $arrays - 1);
            }
        }
    }

    /**
     * Call it outside every world.
     *
     * @return list<string> what was found for the first time
     */
    public function check(): array
    {
        $new = [];
        foreach ($this->objects as $i => $object) {
            $now = self::prints($object);
            foreach ($now + $this->prints[$i] as $what => $print) {
                if (($this->prints[$i][$what] ?? null) === ($now[$what] ?? null)) {
                    continue;
                }
                $line = $this->line($object, (string) $what);
                if (!isset($this->reported[$line])) {
                    $this->reported[$line] = true;
                    $new[] = $line;
                }
            }
            $this->prints[$i] = $now;
        }
        return $new;
    }

    /** @return array<string, string> */
    private static function prints(object $object): array
    {
        $prints = [];
        foreach ((array) $object as $property => $value) {
            $prints[(string) $property] = self::print($value, self::ARRAYS);
        }
        if ($object instanceof ArrayObject) {
            return ['' => self::print($object->getArrayCopy(), self::ARRAYS)] + self::declared($object);
        }
        if ($object instanceof DateTimeInterface) {
            $prints[''] = $object->format('U.u e');
        } elseif ($object instanceof Countable && (new \ReflectionClass($object))->isInternal()) {
            $prints[''] = 'c' . count($object);
        }
        return $prints;
    }

    /**
     * An ArrayObject's cast is what it holds: its own properties are read by name.
     *
     * @return array<string, string>
     */
    private static function declared(ArrayObject $object): array
    {
        $prints = [];
        foreach ((new \ReflectionObject($object))->getProperties() as $property) {
            if (!$property->isStatic() && $property->getDeclaringClass()->isUserDefined() && $property->isInitialized($object)) {
                $prints["\0" . $property->getName()] = self::print($property->getValue($object), self::ARRAYS);
            }
        }
        return $prints;
    }

    private static function print(mixed $value, int $arrays): string
    {
        if (is_object($value)) {
            return 'o' . spl_object_id($value);
        }
        if (is_array($value)) {
            if ($arrays === 0) {
                return 'a' . count($value);
            }
            $print = '';
            foreach ($value as $key => $item) {
                $print .= $key . ':' . self::print($item, $arrays - 1) . ',';
            }
            return 'a' . count($value) . ':' . md5($print);
        }
        if (is_string($value)) {
            return 's' . strlen($value) . ':' . crc32($value);
        }
        return is_resource($value) ? 'r' . get_resource_id($value) : gettype($value) . ':' . var_export($value, true);
    }

    /** $what is a key of an (array) cast, or '' for what one of PHP's own objects holds. */
    private function line(object $object, string $what): string
    {
        if ($what === '') {
            $holder = $this->holders[spl_object_id($object)] ?? null;
            return 'one for all requests, and a request changed it: what the ' . $object::class
                . ($holder !== null ? " in {$holder}" : '') . ' holds';
        }
        $name = self::name($object, $what);
        if (!str_contains($what, "\0") && !property_exists($object::class, $what)) {
            return "one for all requests, and a request changed it: {$name}, a property that was added to the object";
        }
        return "the booted app changed outside every world: {$name}";
    }

    /** "Class::$property" from a key of an (array) cast. */
    private static function name(object $object, string $property): string
    {
        $parts = explode("\0", $property);
        return $object::class . '::$' . end($parts);
    }
}
