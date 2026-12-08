<?php

declare(strict_types=1);

namespace App\Task;

use App\Update\UpdateException;

/**
 * Runs one task that was created by a TaskLauncher (inside the detached
 * process) and writes the outcome into the task file. A handler is a closure
 * that does the work, may report progress through the TaskReporter and returns
 * the summary text; if it throws, the task ends as "failed" with the message.
 */
final class TaskRunner
{
    /**
     * @param array<string, \Closure(TaskReporter): string> $handlers by task kind
     */
    public function __construct(
        private readonly TaskStore $store,
        private readonly array $handlers,
    ) {
    }

    public function run(string $kind, string $id): void
    {
        $task = $this->store->latest($kind);
        if ($task === null || $task['id'] !== $id) {
            throw new UpdateException("task {$kind}/{$id} not found");
        }
        $handler = $this->handlers[$kind] ?? throw new UpdateException("no handler for task kind \"{$kind}\"");

        $task['pid'] = getmypid();
        $this->store->save($task);
        $reporter = new TaskReporter($this->store, $task);

        $summary = null;
        $error = null;
        try {
            $summary = $handler($reporter);
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        $task = $reporter->task();
        $task['status'] = $error === null ? 'finished' : 'failed';
        $task['summary'] = $summary;
        $task['error'] = $error;
        $task['finishedAt'] = time();
        $this->store->save($task);
    }
}
