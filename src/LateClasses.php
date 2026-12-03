<?php

declare(strict_types=1);

namespace Cairo\Laravel;

use ReflectionClass;
use Throwable;

/**
 * The classes that load while requests run and keep an object in a static
 * property, remembered in a file so that the next thread loads them before
 * it serves: a copy of the app has its own statics only for the classes
 * that were there when the server started (Statics). A class whose statics
 * hold no object is left to the thread: what it remembers may be something
 * done to the thread once (a stream wrapper it registered).
 */
final class LateClasses
{
    /** @var list<string> the classes asked for since the last look */
    private array $asked = [];

    /** @var array<string, true> those that loaded and are not in the file */
    private array $late = [];

    public function __construct(private readonly string $file)
    {
        spl_autoload_register(function (string $class): void {
            $this->asked[] = $class;
        }, true, true);
    }

    /** Loads the classes that $file lists. Returns how many are there. */
    public static function load(string $file): int
    {
        $loaded = 0;
        foreach (self::listed($file) as $class) {
            try {
                $loaded += (int) class_exists($class);
            } catch (Throwable) {
                // A class that cannot load any more is not one to keep.
            }
        }
        return $loaded;
    }

    /** Adds to the file the classes that loaded and now keep an object in a static. */
    public function learn(): void
    {
        if ($this->asked === []) {
            return;
        }
        foreach ($this->asked as $class) {
            if (class_exists($class, false) && !AppCopy::runtime($class)) {
                $this->late[$class] = true;
            }
        }
        $this->asked = [];
        $new = [];
        foreach (array_keys($this->late) as $class) {
            if (self::holdsObject((new ReflectionClass($class))->getStaticProperties())) {
                $new[] = $class;
                unset($this->late[$class]);
            }
        }
        if ($new === []) {
            return;
        }
        $all = array_values(array_unique([...self::listed($this->file), ...$new]));
        sort($all);
        $temporary = $this->file . '.' . getmypid() . '.' . mt_rand();
        if (file_put_contents($temporary, implode("\n", $all) . "\n") !== false) {
            rename($temporary, $this->file);
        }
    }

    /** @param array<array-key, mixed> $values */
    private static function holdsObject(array $values, int $arrays = 3): bool
    {
        foreach ($values as $value) {
            if (is_object($value) && !$value instanceof \UnitEnum) {
                return true;
            }
            if (is_array($value) && $arrays > 0 && self::holdsObject($value, $arrays - 1)) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    private static function listed(string $file): array
    {
        return is_file($file) ? array_values(array_filter(array_map('trim', file($file) ?: []))) : [];
    }
}
