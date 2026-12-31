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
- Attaches the configured listener class, if any, to processor events.
  Like the queue name, the listener (`Queue.<config>.listener`) comes from
  the application configuration (`Configure`), not from programmatic
  `QueueManager::setConfig()` calls.
- Binds the processor to the selected queue and consumes messages.
