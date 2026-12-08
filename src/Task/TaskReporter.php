<?php

declare(strict_types=1);

namespace App\Task;

/**
 * What a running task uses to report progress into its task file (the
 * dashboard polls it).
 */
class TaskReporter
{
    /**
     * @param array<string, mixed> $task
     */
    public function __construct(
        private readonly TaskStore $store,
        private array $task,
    ) {
    }

    /**
     * @param string[] $names
     */
    public function setItems(array $names): void
    {
        $this->task['items'] = array_map(
            static fn (string $n): array => ['name' => $n, 'state' => 'pending', 'message' => ''],
            array_values($names),
        );
        $this->store->save($this->task);
    }

    /**
     * @param 'pending'|'running'|'done'|'failed'|'skipped' $state
     */
    public function update(string $name, string $state, string $message = ''): void
    {
        foreach ($this->task['items'] as $i => $item) {
            if ($item['name'] === $name) {
                $this->task['items'][$i] = ['name' => $name, 'state' => $state, 'message' => $message];
                $this->store->save($this->task);

                return;
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function task(): array
    {
        return $this->task;
    }
}
