# Job Attributes

A job class can declare queue defaults as native PHP attributes.
Attributes describe how a job is queued and retried. They never change
the payload: `QueueManager::push()` data handling is unchanged.

Attributes act as class level defaults. Values passed to `push()` for a
single dispatch win over attributes. Between attributes and the legacy
static properties `$maxAttempts`, `$shouldBeUnique`, `$timeout`, and
`$rejectOnTimeout`, the nearest declaration in the class hierarchy wins.

## Declaring attributes

The `Cake\Queue\Attribute` namespace provides nine attributes, each
targeted at the job class:

```php
<?php
declare(strict_types=1);

namespace App\Job;

use Cake\Queue\Attribute\Config;
use Cake\Queue\Attribute\Delay;
use Cake\Queue\Attribute\Expires;
use Cake\Queue\Attribute\MaxAttempts;
use Cake\Queue\Attribute\Priority;
use Cake\Queue\Attribute\Queue;
use Cake\Queue\Attribute\RejectOnTimeout;
use Cake\Queue\Attribute\ShouldBeUnique;
use Cake\Queue\Attribute\Timeout;
use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Enqueue\Client\MessagePriority;
use Interop\Queue\Processor;

#[Config('default')]
#[Queue('emails')]
#[Delay(90)]
#[Expires(3600)]
#[Priority(MessagePriority::HIGH)]
#[MaxAttempts(7)]
#[Timeout(30)]
#[RejectOnTimeout]
#[ShouldBeUnique]
class SendWelcomeEmailJob implements JobInterface
{
    public function execute(Message $message): ?string
    {
        // Send the email.

        return Processor::ACK;
    }
}
```

- `Config(string $config)`: queue config name used for this job.
- `Queue(string $queue)`: queue name to publish to.
- `Delay(int $delay)`: delivery delay in seconds.
- `Expires(int $expires)`: seconds after which an unconsumed message
  expires.
- `Priority(string $priority)`: transport priority, one of the
  `Enqueue\Client\MessagePriority` constants.
- `MaxAttempts(int $maxAttempts)`: maximum number of processing attempts.
- `Timeout(int $timeout)`: execution timeout in seconds for a single run.
- `RejectOnTimeout(bool $rejectOnTimeout = true)`: whether an expired
  timeout rejects the message instead of requeueing it.
- `ShouldBeUnique(bool $shouldBeUnique = true)`: allow only one queued
  copy of the same job class, method, and payload at a time.

Every `push()` for the class above then sends to the `emails` queue of
the `default` config with a 90 second delay, a one hour expiry, and high
priority, without repeating those options at each call site:

```php
QueueManager::push(SendWelcomeEmailJob::class, $data);
```

## Resolution order

Each setting resolves independently, from the most specific source to
the least specific one:

1. Explicit `QueueManager::push()` options.
2. The nearest declaration in the class hierarchy. Levels are checked
   from the job class upwards. At each level an attribute wins over a
   static property declared at the same level. Static properties exist
   only for `MaxAttempts`, `ShouldBeUnique`, `Timeout`, and
   `RejectOnTimeout`.
3. Configured or worker defaults: the queue config named queue, then
   `default`, for `Queue`; the worker `--max-attempts` option, then
   unlimited retries, for `MaxAttempts`; the worker `--job-timeout`
   option, then no timeout, for `Timeout`.

Mixing sources is fine. An explicit `delay` option combines with an
attribute queue, and an attribute delay combines with an explicit queue.

## Static properties still work

The static properties keep working as before. The bake job command
generates attributes for its `--max-attempts` and `--unique` options:

```php
class ExampleJob implements JobInterface
{
    public static $maxAttempts = 3;

    public static $shouldBeUnique = true;
}
```

When both forms are present at the same hierarchy level, the attribute
wins over its static counterpart. This includes opting out of uniqueness
declared by a static property:

```php
#[ShouldBeUnique(false)]
class ExampleJob implements JobInterface
{
    public static $shouldBeUnique = true;
}
```

The job above is not treated as unique.

## Inheritance

Attributes resolve along the class hierarchy from parent to child. An
attribute declared only on a parent class applies to child jobs, and
when parent and child declare the same attribute, the child declaration
wins:

```php
#[Queue('emails')]
abstract class MailJob implements JobInterface
{
}

#[Queue('transactional')]
class PasswordResetJob extends MailJob
{
}
```

`PasswordResetJob` publishes to the `transactional` queue. A sibling
that does not redeclare the attribute publishes to `emails`.

The nearest declaration wins across declaration kinds as well. A static
property redeclared on a child job overrides an attribute inherited from
a parent, and a child attribute overrides an inherited static property.
To opt out of a parent's `#[ShouldBeUnique]`, declare either
`public static $shouldBeUnique = false` or `#[ShouldBeUnique(false)]`
on the child.

## Where each attribute applies

### At dispatch time

`QueueManager::push()` resolves `Config`, `Queue`, `Delay`, `Expires`,
and `Priority` from the job class and carries the values on the dispatch
(see Message Bus Middleware). The sending middleware applies delay,
expiry, and priority to the transport message.

Because resolution happens in `push()`, building a `Dispatch` yourself
and handling it through the dispatch bus directly skips these five
attributes. Pass queue, delay, expiry, and priority explicitly in that
case.

Middleware runs after resolution and can still change the outcome for a
single dispatch with `withQueue()`, `withDelay()`, `withExpires()`, or
`withPriority()` on the dispatch message.

### Uniqueness

`ShouldBeUnique` is read from the class by the dispatch uniqueness check
and again on the consume side when the cache entry is released after
processing. A duplicate dispatch is dropped before sending and resolves
to a skipped `DispatchResult` (see Message Bus Middleware). A unique job
requires `uniqueCache` in the resolved queue config.

### Retries

`MaxAttempts` is read when the message is consumed, through
`Message::getMaxAttempts()`, so it also applies to messages produced by
other means. There is no per-dispatch push option for it: the limit is a
class level setting, with the worker `--max-attempts` option as the
fallback default. A per-message `MaxAttemptsStamp` carried on the
message wins over both the attribute and the static property.

`Timeout` and `RejectOnTimeout` are likewise read when the message is
consumed, through `Message::getTimeout()` and
`Message::getRejectOnTimeout()`, with the worker `--job-timeout` option
as the fallback default for the timeout. Per-message `TimeoutStamp` /
`RejectOnTimeoutStamp` values win over both the attributes and the
static properties (see "Job Timeout" in the Jobs documentation).

## Requeued failed jobs

The queue, config, and priority resolved at push time are stored with
the failed job record and reused when the job is requeued, so later
changes to the class attributes do not affect requeues of messages
already failed. Delay and expiry are transport settings and are not
stored: requeueing applies the current attribute values again.

## Notes

- Attribute values are validated when the job is dispatched: queue,
  config, and priority must be non-empty strings, and delay and expiry
  must be non-negative integers.
- Attributes are read by `Cake\Queue\Attribute\JobAttributeReader` and
  cached per job class for the lifetime of the process. Long-running
  workers and test suites that reload job classes can call
  `JobAttributeReader::clearCache()` to drop the cache.
