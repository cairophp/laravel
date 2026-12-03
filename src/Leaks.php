<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use Closure;
use ReflectionClass;
use Throwable;

/**
 * What the requests of a thread still share when each runs on a copy of the
 * app (Copies), found by looking: the objects of the booted app that
 * changed although no request runs on it, and the statics of classes that
 * loaded after the copies' statics were listed and hold something. A
 * diagnostic: it reads every object of the app at each check.
 */
final class Leaks
{
    private const ARRAYS = 3;

    /** @var list<object> */
    private array $objects;

    /** @var list<array<string, string>> by object: a print of each property */
    private array $prints = [];

    /** @var array<string, true> what was reported */
    private array $reported = [];

    /**
     * @param list<object> $graph the booted app (ObjectGraph::of())
     * @param array<class-string, true> $covered the classes whose statics a copy has its own of
     */
    public function __construct(array $graph, private readonly array $covered)
    {
        $this->objects = array_values(array_filter($graph, static fn (object $object): bool => !$object instanceof Closure));
        foreach ($this->objects as $i => $object) {
            $this->prints[$i] = self::prints($object);
        }
    }

    /** @return list<string> what was found since the last check */
    public function check(): array
    {
        $found = [];
        foreach ($this->objects as $i => $object) {
            foreach (self::prints($object) as $property => $print) {
                if (($this->prints[$i][$property] ?? null) !== $print) {
                    $found[] = 'the booted app changed: ' . self::label($object, $property);
                }
            }
        }
        foreach (get_declared_classes() as $name) {
            if (isset($this->covered[$name]) || AppCopy::runtime($name)) {
                continue;
            }
            $class = new ReflectionClass($name);
            if (!$class->isUserDefined()) {
                continue;
            }
            foreach (self::held($class) as $property) {
                $found[] = "one for the thread: {$name}::\${$property} (its class loaded after the server started)";
            }
        }
        $new = [];
        foreach ($found as $line) {
            if (!isset($this->reported[$line])) {
                $this->reported[$line] = true;
                $new[] = $line;
            }
        }
        return $new;
    }

    /** @return list<string> the statics $class declares whose value is not the declared one */
    private static function held(ReflectionClass $class): array
    {
        $held = [];
        try {
            $declared = $class->getDefaultProperties();
            foreach ($class->getStaticProperties() as $name => $value) {
                $owner = $class->getProperty($name)->getDeclaringClass()->getName();
                if ($owner === $class->getName() && self::print($value, self::ARRAYS) !== self::print($declared[$name] ?? null, self::ARRAYS)) {
                    $held[] = $name;
                }
            }
        } catch (Throwable) {
            // A declared value that cannot be evaluated.
        }
        return $held;
    }

    /** @return array<string, string> */
    private static function prints(object $object): array
    {
        $prints = [];
        foreach ((array) $object as $property => $value) {
            $prints[(string) $property] = self::print($value, self::ARRAYS);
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

    /** "Class::$property" from a key of an (array) cast. */
    private static function label(object $object, string $property): string
    {
        $parts = explode("\0", $property);
        return $object::class . '::$' . end($parts);
    }
}
