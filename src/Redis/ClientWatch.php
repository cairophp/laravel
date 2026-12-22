<?php

declare(strict_types=1);

namespace Cairo\Laravel\Redis;

use Predis\ClientInterface;
use Predis\Command\CommandInterface;
use Predis\Command\Factory;
use Predis\Command\Processor\ProcessorInterface;

/**
 * What the commands of a Predis client did to it, for the pool that gives
 * it to the next request. It is the client's command processor, Predis' own
 * place for what every command passes (a key prefix is one, and stays the
 * next in line): a command made by its name passes it wherever it is made,
 * in the callback of a pipeline or a transaction as well. A raw command or
 * a command object that the connection is handed passes no processor, so
 * the connection tells of it (saw()).
 *
 * It notes a command when it is made, sent or not: a client that is not
 * given on for nothing costs a connection, and nothing else. What ends a
 * MULTI or a WATCH (EXEC, DISCARD, UNWATCH) counts once the command that
 * sent it came back (done()): one that failed, or that was made in a
 * callback that threw and never sent, leaves the client in the middle.
 * Several commands come back at once from a pipeline: they count in the
 * order they were made in, so a WATCH or a MULTI after an EXEC goes on.
 */
final class ClientWatch implements ProcessorInterface
{
    private const CHANGES = 1;
    private const CLIENT = 2;
    private const MULTI = 3;
    private const WATCH = 4;
    private const UNWATCH = 5;
    private const ENDS = 6;

    /**
     * The commands that say something of the client, by Predis' name for
     * them. A change is one for the commands after it: the database, the
     * user, the name, the protocol, or a client that only listens from then on.
     */
    private const NOTED = [
        'SELECT' => self::CHANGES, 'AUTH' => self::CHANGES, 'HELLO' => self::CHANGES, 'SWAPDB' => self::CHANGES,
        'RESET' => self::CHANGES, 'QUIT' => self::CHANGES, 'MONITOR' => self::CHANGES,
        'SUBSCRIBE' => self::CHANGES, 'PSUBSCRIBE' => self::CHANGES, 'SSUBSCRIBE' => self::CHANGES,
        'SYNC' => self::CHANGES, 'PSYNC' => self::CHANGES,
        // A cluster's: the client reads from replicas, or the next command goes to a slot being moved.
        'READONLY' => self::CHANGES, 'READWRITE' => self::CHANGES, 'ASKING' => self::CHANGES,
        'CLIENT' => self::CLIENT,
        'MULTI' => self::MULTI, 'WATCH' => self::WATCH, 'UNWATCH' => self::UNWATCH,
        'EXEC' => self::ENDS, 'DISCARD' => self::ENDS,
    ];

    /**
     * The subcommands of CLIENT that only read. Every other one counts as a
     * change, one that a newer Redis adds too.
     */
    private const CLIENT_READS = ['id' => true, 'info' => true, 'list' => true, 'getname' => true, 'getredir' => true, 'trackinginfo' => true, 'help' => true];

    /** The client is not one for another request any more. */
    public bool $changed = false;

    /** The database (SELECT), the name (CLIENT SETNAME) and the user (AUTH) the client was given last. */
    public ?int $database = null;

    public ?string $name = null;

    /** @var array{0: ?string, 1: string}|null user and password */
    public ?array $auth = null;

    /** The first command that changed the client otherwise (HELLO, a subscription, RESET), by its name. */
    public ?string $other = null;

    /**
     * A WATCH was made on the client. Whatever became of it, the pool has the
     * client let go of its keys before another request gets it: a refusal can
     * come in a reply that reads as any answer does (a raw command's).
     */
    public bool $watched = false;

    private bool $multi = false;

    private bool $watching = false;

    /**
     * What the client is in once every command made since the last one came
     * back has run, in the order they were made in.
     */
    private bool $multiThen = false;

    private bool $watchingThen = false;

    private function __construct(private readonly ?ProcessorInterface $next)
    {
    }

    /**
     * Watches the commands of a client from here on. Not those of a command
     * factory that has no place for a processor, or that another client
     * shares and is watched through already.
     */
    public static function on(ClientInterface $client): void
    {
        $factory = $client->getCommandFactory();
        if ($factory instanceof Factory && !$factory->getProcessor() instanceof self) {
            $factory->setProcessor(new self($factory->getProcessor()));
        }
    }

    /** The watch of a client's commands, or none: such a client is given to nobody else. */
    public static function of(ClientInterface $client): ?self
    {
        $factory = $client->getCommandFactory();
        $watch = $factory instanceof Factory ? $factory->getProcessor() : null;
        return $watch instanceof self ? $watch : null;
    }

    public function process(CommandInterface $command)
    {
        $kind = self::NOTED[$command->getId()] ?? 0;
        if ($kind !== 0) {
            $this->note($kind, $command->getArguments(), $command->getId());
        }
        $this->next?->process($command);
    }

    /**
     * A command that the client is about to be sent and that passes no
     * processor.
     *
     * @param array<array-key, mixed> $arguments in the order they are sent in
     */
    public function saw(string $id, array $arguments): void
    {
        $this->note(self::NOTED[strtoupper($id)] ?? 0, $arguments, strtoupper($id));
    }

    /** @param array<array-key, mixed> $arguments */
    private function note(int $kind, array $arguments, string $id): void
    {
        switch ($kind) {
            case self::CHANGES:
                $this->changed = true;
                $given = array_values($arguments);
                if ($id === 'SELECT' && count($given) === 1 && is_numeric($given[0])) {
                    $this->database = (int) $given[0];
                } elseif ($id === 'AUTH' && (count($given) === 1 || count($given) === 2) && array_filter($given, 'is_string') === $given) {
                    $this->auth = count($given) === 1 ? [null, $given[0]] : [$given[0], $given[1]];
                } elseif ($id !== 'SWAPDB') {
                    // SWAPDB changes the server's databases, not what the client is.
                    $this->other ??= $id;
                }
                break;
            case self::CLIENT:
                // The first that is sent, whatever its key: Predis sends the arguments in their order.
                $given = array_values($arguments);
                $asked = $given[0] ?? null;
                if (is_string($asked) && isset(self::CLIENT_READS[strtolower($asked)])) {
                    break;
                }
                $this->changed = true;
                if (is_string($asked) && strtolower($asked) === 'setname' && count($given) === 2 && is_string($given[1])) {
                    $this->name = $given[1];
                } else {
                    $this->other ??= 'CLIENT';
                }
                break;
            case self::MULTI:
                $this->multi = $this->multiThen = true;
                break;
            case self::WATCH:
                $this->watching = $this->watchingThen = $this->watched = true;
                break;
            case self::UNWATCH:
                // Inside MULTI it is queued, and the keys are let go of by the EXEC that runs it.
                $this->watchingThen = $this->watchingThen && $this->multiThen;
                break;
            case self::ENDS:
                $this->multiThen = $this->watchingThen = false;
                break;
        }
    }

    /** The command of the connection came back: what it ended is ended, and what it began after that goes on. */
    public function done(): void
    {
        $this->multi = $this->multiThen;
        $this->watching = $this->watchingThen;
    }

    /** The command of the connection failed: what it would have ended goes on. */
    public function failed(): void
    {
        $this->multiThen = $this->multi;
        $this->watchingThen = $this->watching;
    }

    /** A command that could not be read: it may have been any. */
    public function unread(): void
    {
        $this->changed = true;
    }

    /** A MULTI or a WATCH is under way on the client. */
    public function open(): bool
    {
        return $this->multi || $this->watching;
    }
}
