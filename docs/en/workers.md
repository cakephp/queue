# Running Workers

Once jobs have been queued, start a worker with:

```bash
bin/cake queue worker
```

The plugin also registers `bin/cake worker` as an alias for the same command.

## Options

- `--config` or `-c`: queue config name. Defaults to `default`.
- `--queue` or `-Q`: queue name to bind to. Defaults to the queue defined by the selected config.
- `--processor` or `-p`: processor name used for Enqueue topic binding.
- `--logger` or `-l`: CakePHP logger name. Used when running with verbose output.
- `--max-jobs` or `-i`: stop after processing a number of jobs.
- `--max-runtime` or `-r`: stop the worker process after running for a number of seconds in total. This bounds the process lifetime and is checked between messages; it does not interrupt a running job. Use `--job-timeout` to bound a single job.
- `--max-attempts` or `-a`: maximum retry count for each job unless the job class declares one (the `MaxAttempts` attribute or the `$maxAttempts` static property). A per-message `MaxAttemptsStamp` overrides both (precedence: stamp, then job class, then this option).
- `--job-timeout`: maximum number of seconds a single job may run. Disabled by default; a per-message `TimeoutStamp` or the job class `Timeout` attribute / `$timeout` static declaration overrides it (precedence: stamp, then job class, then this option). Requires the `pcntl` extension; without it jobs run without a timeout. See "Job Timeout" in the Jobs documentation.
- `--verbose` or `-v`: enable verbose output through the selected logger.

## How Workers Are Built

When a worker starts it:

- Loads the named queue config.
- Instantiates the configured processor class, or consumes through the default
  bus pipeline when none is configured.
- Attaches per-job timeout enforcement, retry limiting and optional failed-job persistence.
- Applies optional consumption limits such as max jobs and max runtime.
- Appends any consumption extensions declared in the connection's
  `consumeExtensions` config (see below).
- Attaches the configured listener class, if any, to processor events.
  Like the queue name, the listener (`Queue.<config>.listener`) comes from
  the application configuration (`Configure`), not from programmatic
  `QueueManager::setConfig()` calls.
- Binds the processor to the selected queue and consumes messages.

## Custom consumption extensions

Additional consumption extensions can be declared in the queue
connection config, next to `consumeMiddleware` / `dispatchMiddleware`:

```php
'default' => [
    // ... existing connection config ...
    'consumeExtensions' => [
        MyReadyExtension::class,
        static fn (?ContainerInterface $container, string $configName, LoggerInterface $logger) => new MyExtension(...),
        $prebuiltExtension,
    ],
],
```

The key is deliberately connection-level, **not** inside `url` or
`url.extensions`: only the `url` value reaches the client config
validator, which rejects unknown keys there. With no
`consumeExtensions` key (or an empty list) the built-in chain is
built exactly as before.

Entries are resolved once, when the worker builds its consumption
chain, mirroring bus middleware resolution:

- A prebuilt instance implementing at least one Enqueue consumption
  phase interface (for example `StartExtensionInterface` for an
  `onStart` hook that runs before any message is received) is used
  as-is.
- A closure is invoked once with the container (which may be `null`
  when no application container is built in the worker), the config
  name and the worker logger. It may return an instance or a
  class-string, which is then resolved like a class entry.
- A class-string (or container service id) registered in the
  container is resolved from the container, exactly like jobs and
  bus middleware. Otherwise it is instantiated directly only when
  it can be built without constructor arguments.

A non-array config value, an unknown class, a class needing constructor arguments without a container registration, or an entry implementing no consumption phase interface fails loudly with an `InvalidArgumentException` at worker start. Entries are never skipped silently.

User extensions are appended after the built-ins, in config order.
Extensions are built once per worker and must be stateless per
message (the same rule as shared bus middleware instances); a
prebuilt instance from config is reused across workers built from
that config.
