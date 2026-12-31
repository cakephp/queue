# Defining and Queueing Jobs

## Defining Jobs

Jobs are classes that implement `Cake\Queue\Job\JobInterface`. They receive a `Cake\Queue\Job\Message` instance and return one of the `Interop\Queue\Processor` status constants.

```php
<?php
declare(strict_types=1);

namespace App\Job;

use Cake\Log\LogTrait;
use Cake\Queue\Job\JobInterface;
use Cake\Queue\Job\Message;
use Interop\Queue\Processor;

class ExampleJob implements JobInterface
{
    use LogTrait;

    public static $maxAttempts = 3;

    public static $shouldBeUnique = false;

    public function execute(Message $message): ?string
    {
        $id = $message->getArgument('id');
        $data = $message->getArgument('data');

        $this->log(sprintf('%d %s', $id, $data));

        return Processor::ACK;
    }
}
```

Job classes can use constructor injection in the same way as controllers or commands.

## Message Access

The `Message` object exposes:

- `getArgument($key = null, $default = null)` to fetch the full payload or a nested value using `Hash::get()` notation.
- `getMaxAttempts()` to read the effective attempt budget for this message (see "Job Properties").
- `getTimeout()` / `getRejectOnTimeout()` to read the effective execution timeout for this message (see "Job Timeout").
- `getMetadata()` to read the envelope metadata recorded next to the payload (see "Message Metadata Envelope").
- `getContext()` to access the original queue context.
- `getOriginalMessage()` to access the broker-specific message object.
- `getParsedBody()` to inspect the parsed queue body.

## Return Values

A job may return:

- `Processor::ACK` when processing succeeded and the message should be removed.
- `Processor::REJECT` when processing failed permanently and the message should be removed.
- `Processor::REQUEUE` when the job should be retried later.
- `null`, which is treated as `Processor::ACK`.

Returning any other value is treated as a failure and results in the message being requeued.

## Job Properties

- `maxAttempts` limits how many times a job can be retried after an exception or explicit `Processor::REQUEUE`. If unset, the worker's `--max-attempts` option applies. If neither is set, retries are unlimited. A per-message budget beats both: attach `new \Cake\Queue\Bus\Stamp\MaxAttemptsStamp($n)` through the `stamps` push option or a dispatch middleware, and that message is attempted at most `$n` times in total (including the first attempt), whatever the job class and the worker command say. The stamp travels in `metadata.stamps`, so the budget survives retries and failed-job requeue; corrupt stamp rows are skipped and fall back to the job property, then to the worker option or unlimited.
- `shouldBeUnique` allows only one queued copy of the same job class, method, and payload. Duplicate pushes are ignored. This requires `uniqueCache` in the queue configuration. When the payload is a DTO, its class is also factored into the uniqueness check, so two different DTO classes with coincidentally identical data are never treated as duplicates of each other. Stamp values are not part of the uniqueness check, so a duplicate push carrying a different `MaxAttemptsStamp` is still skipped and the first stamp stands.

Jobs can also declare these and other queue defaults with attributes instead of static properties. See [Job Attributes](/job-attributes) for the full set and the resolution order.

- `timeout` and `rejectOnTimeout` are covered in "Job Timeout" below.

## Job Timeout

A job can carry an execution timeout in whole seconds. When it expires while the job runs, the job is interrupted with a `Cake\Queue\Job\JobTimeoutException` thrown into its stack, and the message follows the normal failure path (requeue, subject to the attempt budget), unless `rejectOnTimeout` makes the timeout terminal (reject, optionally stored as a failed job).

Timeouts are **disabled by default**: nothing is armed unless a value resolves for the message. Precedence, highest first:

1. `TimeoutStamp` / `RejectOnTimeoutStamp` on the message (via the `timeout`/`rejectOnTimeout` push options, the `stamps` option, or a dispatch middleware);
2. the job class `Timeout` / `RejectOnTimeout` attributes or the statics `public static $timeout` and `public static $rejectOnTimeout` (at the same hierarchy level the attribute wins — see "Job Attributes");
3. the worker `--job-timeout` option.

```php
#[Timeout(30)]
#[RejectOnTimeout(true)]
class ExampleJob implements JobInterface
{
    // Or equivalently, without attributes:
    // public static $timeout = 30;
    // public static $rejectOnTimeout = true;
}
```

Requirements and limitations:

- This timeout bounds a single job execution only. It is distinct from the worker `--max-runtime` option (whole process lifetime, checked between messages), from `receiveTimeout` (poll wait in milliseconds while idle) and from `expires` (broker TTL before consumption).
- Graceful-shutdown signal handling is separate: Enqueue's `SignalExtension` catches `SIGTERM`/`SIGQUIT`/`SIGINT` and stops consumption between messages without interrupting the running job. This timeout instead uses `SIGALRM` per message to interrupt the job itself at its deadline.
- The `pcntl` extension is required. Without it, timeouts are silently disabled (a debug log records this once); jobs still run normally.
- Timeouts are whole seconds (`pcntl_alarm()` granularity). A declared timeout of `0` (attribute or static) disables the timeout for that job class, including any worker `--job-timeout` fallback.
- When `rejectOnTimeout` is enabled, an expired timeout is terminal even if the job catches the exception and tries to continue or return success: the result is converted to a reject. With reject-on-timeout disabled, code inside the job that catches `Throwable` around the whole execution can swallow the deadline and have its result stand; do not do that around long-running work.
- A handler cannot run while the engine is inside a blocking native call (for example `curl_exec` in libcurl) until that call returns. Jobs performing HTTP calls still need client-side timeouts.
- The timeout applies to worker consumption only, not to jobs invoked synchronously inside a web request.
- An opt-in kill mode (the `killOnTimeout` argument of `TimeoutExtension` / `BusFactory::consumeExtensions()`; no CLI flag) terminates the worker process with `SIGKILL` instead of unwinding the job. It is only safe with transports that redeliver unacked messages after a visibility timeout; with at-most-once transports such as the filesystem transport, which removes a message on receive, the killed job's message is lost.

## Queueing Jobs

Use `Cake\Queue\QueueManager` to publish a job:

```php
use App\Job\ExampleJob;
use Cake\Queue\QueueManager;

$data = ['id' => 7, 'is_premium' => true];
$options = ['config' => 'default'];

QueueManager::push(ExampleJob::class, $data, $options);
```

The plugin also registers `Cake\Queue\QueueService` in the application container.
Inject it into a command or another service to publish jobs with the same
arguments and return value as `QueueManager::push()`.

```php
use App\Job\ExampleJob;
use Cake\Queue\QueueService;

class ReportPublisher
{
    public function __construct(private readonly QueueService $queue)
    {
    }

    public function publish(int $id): void
    {
        $this->queue->push(ExampleJob::class, ['id' => $id]);
    }
}
```

The injected service and the static API share the same transport clients.
Each separately constructed `QueueService` uses the queue configurations
registered with `QueueManager` and keeps its own clients.

Arguments:

- The first argument is the job class name.
- The second argument is an optional JSON-serializable payload array.
- The third argument is an optional array of queueing options.

Supported options:

- `config`: queue config name. Defaults to the job's `Config` attribute value, then `default`.
- `delay`: delay processing by a number of seconds. Broker support varies. Defaults to the job's `Delay` attribute value, then `null`.
- `expires`: expire the message after a number of seconds if it has not been consumed. Defaults to the job's `Expires` attribute value, then `null`.
- `metadata`: optional envelope array recorded on the message body next to `data` (e.g. `tags`, `_uniqueId`, `batch_id`). Unlike `data` it is never passed to the job or hydrated into a DTO. Omitted from the body when empty. Defaults to `[]`.
- `priority`: one of `\Enqueue\Client\MessagePriority::VERY_LOW`, `LOW`, `NORMAL`, `HIGH`, or `VERY_HIGH`. Defaults to the job's `Priority` attribute value, then `null`.
- `queue`: queue name to use. Defaults to the job's `Queue` attribute value, then the configured queue, then `default`.
- `stamps`: list of `Cake\Queue\Bus\StampInterface` carried by the dispatch envelope and written to the message `metadata.stamps` (see "Message Bus"). For example, `new \Cake\Queue\Bus\Stamp\MaxAttemptsStamp(5)` sets the per-message attempt budget. Defaults to `[]`.
- `timeout`: per-message execution timeout in seconds, carried as a `TimeoutStamp` (see "Job Timeout"). Overrides any `TimeoutStamp` given through `stamps`. Default `null`.
- `rejectOnTimeout`: whether an expired timeout rejects the message instead of requeueing it, carried as a `RejectOnTimeoutStamp`. Overrides any `RejectOnTimeoutStamp` given through `stamps`. Default `null`.

## Dispatching and Receiving DTOs

Instead of an array, `QueueManager::push()` also accepts a DTO object as the payload:

```php
use App\Dto\OrderDto;
use App\Job\ProcessOrderJob;
use Cake\Queue\QueueManager;

$order = new OrderDto(id: 7, customer: 'Acme Corp');

QueueManager::push(ProcessOrderJob::class, $order);
```

The DTO is serialized into the same JSON-safe array that a plain array payload would produce (via `jsonSerialize()` when the DTO implements `JsonSerializable`, otherwise its public properties). The DTO's class name is also recorded on the message as metadata (used for `shouldBeUnique` hashing and debugging). If you only have an array at the dispatch site but still want that metadata recorded, pass the class via the `dtoClass` option:

```php
QueueManager::push(ProcessOrderJob::class, $data, [
    'dtoClass' => OrderDto::class,
]);
```

A plain array push with no `dtoClass` option behaves exactly as before; the message body is unchanged.

### Receiving a DTO in a job

Call `Message::getDto()` with the class your job expects. The expected type comes from your code, not from the message body — that way a tampered queue message cannot choose which class gets instantiated. `getArgument()` keeps returning the raw array:

```php
public function execute(Message $message): ?string
{
    $order = $message->getDto(OrderDto::class);
    $id = $message->getArgument('id'); // the raw array is still available

    return Processor::ACK;
}
```

If the payload cannot be hydrated into the given class, `getDto()` throws. Jobs that still need to accept legacy array-only messages can catch that exception (or keep using `getArgument()` only) while they migrate.

### Supported DTO classes

Hydration mirrors the DTO conventions used elsewhere in CakePHP (`#[RequestToDto]` for controllers, `SelectQuery::projectAs()` for the ORM), so the same DTO class can be reused across all three:

- **Constructor reflection** — a plain class (typically `readonly`) with typed, named constructor parameters. Nested DTOs are resolved from the parameter's type hint, and arrays of DTOs via the `#[CollectionOf]` attribute:

  ```php
  use Cake\ORM\Attribute\CollectionOf;

  readonly class OrderDto
  {
      /**
       * @param array<int, \App\Dto\OrderItemDto> $items
       */
      public function __construct(
          public int $id,
          public string $customer,
          #[CollectionOf(OrderItemDto::class)]
          public array $items = [],
      ) {
      }
  }
  ```

- **`createFromArray()` factory** — if the DTO class defines a static `createFromArray(array $data, bool $nested = false): static` method, it's used instead of reflection.

## Message Metadata Envelope

Besides the payload (`data`), a message can carry an envelope of bookkeeping fields in a sibling `metadata` section:

```php
QueueManager::push(ProcessOrderJob::class, $order, [
    'metadata' => ['tags' => ['finance'], '_uniqueId' => $uuid],
]);
```

```php
public function execute(Message $message): ?string
{
    $order = $message->getDto(OrderDto::class);
    $tags = $message->getMetadata()['tags'] ?? [];

    return Processor::ACK;
}
```

Rules:

- `metadata` travels next to `data`, never inside it, so the payload stays pure and DTO-safe.
- It is never passed to the job and never hydrated into a DTO — read it with `Message::getMetadata()`, which returns `[]` for legacy messages without an envelope.
- It is omitted from the message body when empty, so pushes without it produce byte-identical bodies.
- It survives failed-job storage and requeue (see Failed Jobs).

### Third-party payload

The envelope is intentionally opaque to this plugin: it is a carrier for third-party producer and monitoring software, which may write bookkeeping fields at dispatch time and read them back on the worker side. The base plugin transports and persists the envelope but never interprets its keys — what a tag means, and which keys matter, is defined by those consumers.
