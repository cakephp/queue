<?php
declare(strict_types=1);

/**
 * CakePHP(tm) : Rapid Development Framework (https://cakephp.org)
 * Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org/)
 *
 * Licensed under The MIT License
 * For full copyright and license information, please see the LICENSE.txt
 * Redistributions of files must retain the above copyright notice.
 *
 * @copyright     Copyright (c) Cake Software Foundation, Inc. (https://cakefoundation.org/)
 * @link          https://cakephp.org CakePHP(tm) Project
 * @since         0.1.0
 * @license       https://opensource.org/licenses/MIT MIT License
 */
namespace Cake\Queue\Command;

use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\Queue\Bus\BusFactory;
use Cake\Queue\Bus\NonSendableStampInterface;
use Cake\Queue\Bus\StampInterface;
use Cake\Queue\QueueManager;
use Exception;
use Throwable;

class RequeueCommand extends Command
{
    use LocatorAwareTrait;

    /**
     * Get the command name.
     *
     * @return string
     */
    public static function defaultName(): string
    {
        return 'queue requeue';
    }

    /**
     * Gets the option parser instance and configures it.
     *
     * @return \Cake\Console\ConsoleOptionParser
     */
    public function getOptionParser(): ConsoleOptionParser
    {
        $parser = parent::getOptionParser();

        $parser->setDescription('Requeue failed jobs.');

        $parser->addArgument('ids', [
            'required' => false,
            'help' => 'Requeue jobs by the FailedJob ID (comma-separated).',
        ]);
        $parser->addOption('class', [
            'help' => 'Requeue jobs by the job class.',
        ]);
        $parser->addOption('queue', [
            'help' => 'Requeue jobs by the queue the job was received on.',
        ]);
        $parser->addOption('config', [
            'help' => 'Requeue jobs by the config used to queue the job.',
        ]);
        $parser->addOption('force', [
            'help' => 'Automatically assume yes in response to confirmation prompt.',
            'short' => 'f',
            'boolean' => true,
        ]);

        return $parser;
    }

    /**
     * @param \Cake\Console\Arguments $args Arguments
     * @param \Cake\Console\ConsoleIo $io ConsoleIo
     * @return int
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        /** @var \Cake\Queue\Model\Table\FailedJobsTable $failedJobsTable */
        $failedJobsTable = $this->getTableLocator()->get('Cake/Queue.FailedJobs');

        $jobsToRequeueQuery = $failedJobsTable->find();

        if ($args->hasArgument('ids')) {
            $idsArg = $args->getArgument('ids');

            if ($idsArg !== null) {
                $ids = explode(',', $idsArg);

                $jobsToRequeueQuery->whereInList('id', $ids);
            }
        }

        if ($args->hasOption('class')) {
            $jobsToRequeueQuery->where(['class' => $args->getOption('class')]);
        }

        if ($args->hasOption('queue')) {
            $jobsToRequeueQuery->where(['queue' => $args->getOption('queue')]);
        }

        if ($args->hasOption('config')) {
            $jobsToRequeueQuery->where(['config' => $args->getOption('config')]);
        }

        $requeueingCount = $jobsToRequeueQuery->count();

        if (!$requeueingCount) {
            $io->out('0 jobs found.');

            return self::CODE_SUCCESS;
        }

        if (!$args->getOption('force')) {
            $confirmed = $io->askChoice(sprintf('Requeue %s jobs?', $requeueingCount), ['y', 'n'], 'n');

            if ($confirmed !== 'y') {
                return self::CODE_SUCCESS;
            }
        }

        $io->out(sprintf('Requeueing %s jobs.', $requeueingCount));

        $succeededCount = 0;
        $failedCount = 0;

        /** @var array<\Cake\Queue\Model\Entity\FailedJob> $jobsToRequeue */
        $jobsToRequeue = $jobsToRequeueQuery->all();
        foreach ($jobsToRequeue as $failedJob) {
            $io->verbose(sprintf('Requeueing FailedJob with ID %d.', $failedJob->id));
            try {
                [$metadata, $stamps] = static::splitStampsFromMetadata(
                    $failedJob->metadata ?? [],
                    (string)$failedJob->config,
                );
                QueueManager::push(
                    [$failedJob->class, $failedJob->method],
                    $failedJob->data,
                    [
                        'config' => $failedJob->config,
                        'priority' => $failedJob->priority,
                        'queue' => $failedJob->queue,
                        'dtoClass' => $failedJob->dto_class ?? null,
                        'metadata' => $metadata,
                        'stamps' => $stamps,
                    ],
                );

                $failedJobsTable->deleteOrFail($failedJob);

                $succeededCount++;
            } catch (Exception $e) {
                $io->err('Exception occurred while requeueing FailedJob with ID ' . $failedJob->id);
                $io->err((string)$e);

                $failedCount++;
            }
        }

        if ($failedCount !== 0) {
            $io->err(sprintf('Failed to requeue %d jobs.', $failedCount));
        }

        if ($succeededCount !== 0) {
            $io->success($succeededCount . ' jobs requeued.');
        }

        return self::CODE_SUCCESS;
    }

    /**
     * Split stored wire stamp rows out of failed-job metadata.
     *
     * Failed rows keep the whole transport `metadata`, stamps included. The
     * reserved `metadata.stamps` key cannot go back through `push()` verbatim,
     * so hydrate the rows into stamp objects for the `stamps` option and return
     * the remaining metadata without the reserved key. Unknown types, corrupt
     * rows and in-memory stamps are skipped, mirroring the consume parser.
     *
     * @param mixed $metadata Stored failed-job metadata.
     * @param string $configName Queue config name used for the stamp registry.
     * @return array{array<string, mixed>, list<\Cake\Queue\Bus\StampInterface>}
     */
    protected static function splitStampsFromMetadata(mixed $metadata, string $configName): array
    {
        if (!is_array($metadata)) {
            return [[], []];
        }

        $rows = $metadata['stamps'] ?? [];
        unset($metadata['stamps']);
        if (!is_array($rows)) {
            return [$metadata, []];
        }

        try {
            $types = BusFactory::stampTypes($configName);
        } catch (Exception) {
            $types = [];
        }

        $stamps = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $type = $row['type'] ?? null;
            if (!is_string($type)) {
                continue;
            }
            $class = $types[$type] ?? null;
            if ($class === null || !class_exists($class)) {
                continue;
            }
            if (!is_subclass_of($class, StampInterface::class, true)) {
                continue;
            }
            if (is_subclass_of($class, NonSendableStampInterface::class, true)) {
                continue;
            }
            try {
                $stamps[] = $class::fromArray($row);
            } catch (Throwable) {
                continue;
            }
        }

        return [$metadata, $stamps];
    }
}
