<?php

declare(strict_types=1);

namespace App\Ollama;

use App\Dashboard\Format;

/**
 * Makes sense of the progress lines Ollama streams while it pulls a model:
 * several layers (blobs) are downloaded, each with its own total and completed
 * bytes. The overall figure is completed/total of all layers seen so far - it
 * can jump when a new layer shows up, so it is shown as an approximation.
 */
final class OllamaPullProgress
{
    /** @var array<string, array{total: int, completed: int}> by layer digest */
    private array $layers = [];
    private string $phase = 'wird gestartet';

    /**
     * @param array<string, mixed> $line one decoded line of the stream
     */
    public function feed(array $line): void
    {
        $status = (string) ($line['status'] ?? '');

        if (isset($line['digest'], $line['total']) && (int) $line['total'] > 0) {
            $this->layers[(string) $line['digest']] = ['total' => (int) $line['total'], 'completed' => (int) ($line['completed'] ?? 0)];
            $this->phase = 'wird geladen';

            return;
        }

        $this->phase = match (true) {
            str_starts_with($status, 'pulling manifest') => 'Verzeichnis wird geholt',
            str_starts_with($status, 'verifying') => 'wird geprüft',
            str_starts_with($status, 'writing manifest'), str_starts_with($status, 'removing') => 'wird abgeschlossen',
            $status === 'success' => 'fertig',
            default => $this->phase,
        };
    }

    public function totalBytes(): int
    {
        return array_sum(array_column($this->layers, 'total'));
    }

    public function completedBytes(): int
    {
        return array_sum(array_column($this->layers, 'completed'));
    }

    public function percent(): ?int
    {
        $total = $this->totalBytes();

        return $total > 0 ? min(100, (int) floor($this->completedBytes() / $total * 100)) : null;
    }

    /** e.g. "37 % (1,8 GB von 4,7 GB)" or "wird geprueft" */
    public function describe(): string
    {
        $percent = $this->percent();
        if ($percent === null || $this->phase !== 'wird geladen') {
            return $this->phase;
        }

        return "{$percent} % (" . Format::bytes($this->completedBytes()) . ' von ' . Format::bytes($this->totalBytes()) . ')';
    }
}
