<?php

declare(strict_types=1);

namespace App\Check;

/**
 * All points of one run of the system check, with the overall verdict.
 */
final class CheckReport
{
    /**
     * @param CheckItem[] $items
     */
    public function __construct(
        public readonly array $items,
        /** unix time the run ended */
        public readonly int $finishedAt,
    ) {
    }

    /** @return CheckItem[] the points that are a warning or an error */
    public function problems(): array
    {
        return array_values(array_filter($this->items, static fn (CheckItem $i): bool => $i->isProblem()));
    }

    public function errorCount(): int
    {
        return count(array_filter($this->items, static fn (CheckItem $i): bool => $i->status === CheckItem::ERROR));
    }

    public function warningCount(): int
    {
        return count(array_filter($this->items, static fn (CheckItem $i): bool => $i->status === CheckItem::WARN));
    }

    /** "Alles in Ordnung" or "3 Hinweise (1 Fehler, 2 Warnungen)" */
    public function verdict(): string
    {
        $problems = count($this->problems());
        if ($problems === 0) {
            return 'Alles in Ordnung';
        }

        $parts = [];
        if ($this->errorCount() > 0) {
            $parts[] = $this->errorCount() === 1 ? '1 Fehler' : $this->errorCount() . ' Fehler';
        }
        if ($this->warningCount() > 0) {
            $parts[] = $this->warningCount() === 1 ? '1 Warnung' : $this->warningCount() . ' Warnungen';
        }

        return ($problems === 1 ? '1 Hinweis' : $problems . ' Hinweise') . ' (' . implode(', ', $parts) . ')';
    }

    /**
     * @return array{finished_at: int, verdict: string, items: array<int, array<string, string>>}
     */
    public function toArray(): array
    {
        return [
            'finished_at' => $this->finishedAt,
            'verdict' => $this->verdict(),
            'items' => array_map(static fn (CheckItem $i): array => $i->toArray(), $this->items),
        ];
    }

    /**
     * @param array<string, mixed> $d
     */
    public static function fromArray(array $d): self
    {
        return new self(array_map(CheckItem::fromArray(...), (array) ($d['items'] ?? [])), (int) ($d['finished_at'] ?? 0));
    }
}
