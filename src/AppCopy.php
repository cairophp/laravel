<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Closure;
use ReflectionClass;
use ReflectionFunction;

/**
 * Copies of a booted app, made without booting again: every object the app
 * is made of is cloned, and each property of a clone that named one of the
 * app's objects names that object's clone. What to clone and which
 * properties to point over is worked out once (the plan), so a copy costs a
 * clone for each object and an assignment for each such property.
 *
 * What a copy shares with the app it was made from: the objects PHP cannot
 * clone or that are PHP's own (a PDO, an ArrayObject), Cairo's, and what a
 * closure captured with `use`, which PHP has no way to replace.
 */
final class AppCopy
{
    private const ARRAYS = 6;

    /** @var list<object> what a copy has its own of, the root first */
    private array $objects = [];

    /** @var list<int> spl_object_id() of each of $objects */
    private array $ids = [];

    /** @var array<int, list<array{Closure, list<string>}>> by object: a setter of a class and the properties it points over */
    private array $plan = [];

    /** @var array<int, class-string> by object: the class to make anew, where a clone could not be pointed over (readonly) */
    private array $rebuilt = [];

    /** @var array<int, int> by closure: the object it is bound to */
    private array $bound = [];

    /** @var array<class-string, Closure> */
    private array $setters = [];

    /** @var array<string, int> what stays one for all copies => how many */
    public readonly array $shared;

    /** How many closures captured an object of the app with `use`: they go on naming the app's own. */
    public readonly int $captured;

    /** @var array<string, int> "file:line (what it captured)" of those closures => how many */
    public array $capturing = [];

    /** @param list<object> $graph ObjectGraph::of($root): the root first */
    public function __construct(array $graph)
    {
        $shared = [];
        $index = [];
        foreach ($graph as $object) {
            $class = new ReflectionClass($object);
            if ($object instanceof Closure) {
                continue;
            }
            if ($class->isInternal() || !$class->isCloneable() || self::runtime($class->getName())) {
                $shared[$class->getName()] = ($shared[$class->getName()] ?? 0) + 1;
                continue;
            }
            $index[spl_object_id($object)] = count($this->objects);
            $this->objects[] = $object;
        }
        $captured = 0;
        foreach ($graph as $object) {
            if ($object instanceof Closure) {
                $captured += $this->closure($object, $index);
            }
        }
        foreach ($this->objects as $i => $object) {
            $this->ids[$i] = spl_object_id($object);
            $object instanceof Closure || $this->plan($i, $object, $index);
        }
        ksort($shared);
        $this->shared = $shared;
        $this->captured = $captured;
    }

    /** Whether $class is one of Cairo's own, whose objects and statics are the thread's. */
    public static function runtime(string $class): bool
    {
        return str_starts_with($class, 'Cairo\\') && !str_starts_with($class, 'Cairo\\Laravel\\') && !str_starts_with($class, 'Cairo\\Octane\\');
    }

    public function count(): int
    {
        return count($this->objects);
    }

    /**
     * A new copy.
     *
     * @return array<int, object> the copy of each object, by the spl_object_id() of the app's own
     */
    public function make(): array
    {
        $map = [];
        foreach ($this->objects as $i => $object) {
            if (!isset($this->bound[$i])) {
                $map[$this->ids[$i]] = isset($this->rebuilt[$i])
                    ? (new ReflectionClass($this->rebuilt[$i]))->newInstanceWithoutConstructor()
                    : clone $object;
            }
        }
        foreach ($this->bound as $i => $to) {
            $map[$this->ids[$i]] = Closure::bind($this->objects[$i], $map[$this->ids[$to]]);
        }
        foreach ($this->plan as $i => $steps) {
            $copy = $map[$this->ids[$i]];
            foreach ($steps as [$set, $names]) {
                $set($copy, $this->objects[$i], $names, $map);
            }
        }
        return $map;
    }

    /** The copy of the root in what make() returned. */
    public function root(array $map): object
    {
        return $map[$this->ids[0]];
    }

    /**
     * $value with the app's objects in it replaced by their copies.
     *
     * @param array<int, object> $map
     */
    public static function mapped(mixed $value, array $map, int $arrays = self::ARRAYS): mixed
    {
        if (is_object($value)) {
            return $map[spl_object_id($value)] ?? $value;
        }
        if (is_array($value) && $arrays > 0) {
            foreach ($value as $key => $item) {
                if (is_object($item)) {
                    if (isset($map[$id = spl_object_id($item)])) {
                        $value[$key] = $map[$id];
                    }
                } elseif (is_array($item)) {
                    $value[$key] = self::mapped($item, $map, $arrays - 1);
                }
            }
        }
        return $value;
    }

    /**
     * Whether $value names an object that a copy has its own of.
     *
     * @param array<int, int> $index
     */
    public static function names(mixed $value, array $index, int $arrays = self::ARRAYS): bool
    {
        if (is_object($value)) {
            return isset($index[spl_object_id($value)]);
        }
        if (is_array($value) && $arrays > 0) {
            foreach ($value as $item) {
                if ((is_object($item) || is_array($item)) && self::names($item, $index, $arrays - 1)) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return array<int, true> by spl_object_id(): the app's objects that a copy has its own of */
    public function copied(): array
    {
        return array_fill_keys($this->ids, true);
    }

    /**
     * A closure bound to an object of the app is bound to the copy in a
     * copy. Returns 1 when it captured one with `use`, which stays.
     *
     * @param array<int, int> $index
     */
    private function closure(Closure $closure, array &$index): int
    {
        $function = new ReflectionFunction($closure);
        $this_ = $function->getClosureThis();
        if ($this_ !== null && isset($index[spl_object_id($this_)])) {
            $index[spl_object_id($closure)] = count($this->objects);
            $this->bound[count($this->objects)] = $index[spl_object_id($this_)];
            $this->objects[] = $closure;
        }
        $captured = [];
        foreach ($function->getClosureUsedVariables() as $name => $value) {
            if (self::names($value, $index)) {
                $captured[] = '$' . $name . (is_object($value) ? ' ' . $value::class : '');
            }
        }
        if ($captured !== []) {
            $where = $function->getFileName() . ':' . $function->getStartLine() . ' (' . implode(', ', $captured) . ')';
            $this->capturing[$where] = ($this->capturing[$where] ?? 0) + 1;
        }
        return (int) ($captured !== []);
    }

    /** @param array<int, int> $index */
    private function plan(int $i, object $object, array $index): void
    {
        $steps = [];
        $all = [];
        $readonly = false;
        foreach (self::properties($object) as [$name, $scope, $fixed, $value]) {
            $all[$scope][] = $name;
            if (self::names($value, $index)) {
                $steps[$scope][] = $name;
                $readonly = $readonly || $fixed;
            }
        }
        if ($readonly) {
            $this->rebuilt[$i] = $object::class;
            $steps = $all;
        }
        foreach ($steps as $scope => $names) {
            $this->plan[$i][] = [$this->setter($scope), $names];
        }
    }

    /**
     * @return list<array{string, class-string, bool, mixed}> name, the class to set it from, readonly, value:
     *         each property of $object that has a value
     */
    private static function properties(object $object): array
    {
        $properties = [];
        $seen = [];
        for ($class = new ReflectionClass($object); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getProperties() as $property) {
                $name = $property->getName();
                $declared = $property->getDeclaringClass()->getName();
                if ($property->isStatic() || $declared !== $class->getName() || isset($seen[$name . ($property->isPrivate() ? "\0" . $declared : '')])) {
                    continue;
                }
                $seen[$name . ($property->isPrivate() ? "\0" . $declared : '')] = true;
                if ((PHP_VERSION_ID >= 80400 && $property->isVirtual()) || !$property->isInitialized($object)) {
                    continue;
                }
                $properties[] = [$name, $declared, $property->isReadOnly(), $property->getValue($object)];
            }
        }
        foreach (get_object_vars($object) as $name => $value) {
            if (!isset($seen[$name])) {
                $properties[] = [(string) $name, $object::class, false, $value];  // added to the object
            }
        }
        return $properties;
    }

    /** What sets properties that $scope declared, from inside it. */
    private function setter(string $scope): Closure
    {
        return $this->setters[$scope] ??= Closure::bind(
            static function (object $copy, object $from, array $names, array $map): void {
                foreach ($names as $name) {
                    $copy->$name = AppCopy::mapped($from->$name, $map);
                }
            },
            null,
            $scope
        );
    }
}
