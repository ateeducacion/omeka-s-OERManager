<?php

declare(strict_types=1);

namespace OERManager\Service\Usage;

/**
 * How many times each REA was opened and downloaded, by month (TASK-112,
 * ADR-0051). A line holds the kind and the item id, and nothing about who did
 * it or when: `o7` is one more opening of item 7. Files, and not settings or
 * RDF values: Omeka loads every setting on every request, and a value would
 * touch the REA on each visit.
 *
 * Adding is one append under a lock. A month that has ended is added up once
 * into a JSON file, the first time somebody reads it.
 */
class UsageStore
{
    public const OPEN = 'o';
    public const DOWNLOAD = 'd';

    /** About two and a half million lines a month: beyond it somebody is playing, and the disk matters more. */
    public const MAX_BYTES = 20_000_000;

    /** @var array<string, array<int, array{open:int, download:int}>> */
    private array $read = [];

    public function __construct(
        private readonly string $dir,
        private readonly ?\DateTimeImmutable $now = null,
        private readonly int $maxBytes = self::MAX_BYTES
    ) {
    }

    /** @return bool false when it could not be written; the caller has nothing else to do */
    public function add(string $kind, int $itemId): bool
    {
        if (!in_array($kind, [self::OPEN, self::DOWNLOAD], true) || $itemId < 1) {
            return false;
        }
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0770, true) && !is_dir($this->dir)) {
            return false;
        }
        $file = $this->dir . '/' . $this->month() . '.log';
        clearstatcache(true, $file);
        if (is_file($file) && filesize($file) >= $this->maxBytes) {
            return false;
        }
        return false !== @file_put_contents($file, $kind . $itemId . "\n", FILE_APPEND | LOCK_EX);
    }

    /**
     * @param int|null $year null for all of them
     * @return array<int, array{open:int, download:int}> by item id; an item without uses is not in it
     */
    public function totals(?int $year = null): array
    {
        $key = (string) $year;
        if (isset($this->read[$key])) {
            return $this->read[$key];
        }
        $totals = [];
        $prefix = null === $year ? '????' : sprintf('%04d', $year);
        foreach (glob($this->dir . '/' . $prefix . '-??.log') ?: [] as $log) {
            if (basename($log, '.log') < $this->month()) {
                $this->close($log);
            }
            // This month, or one that could not be closed.
            $totals = self::sum($totals, self::count($log));
        }
        foreach (glob($this->dir . '/' . $prefix . '-??.json') ?: [] as $file) {
            $totals = self::sum($totals, self::stored($file));
        }
        return $this->read[$key] = $totals;
    }

    /** The month that ended, from lines to totals. A second reader finds the lock taken and waits. */
    private function close(string $log): void
    {
        $lock = @fopen($this->dir . '/.lock', 'c');
        if (false === $lock) {
            return;
        }
        flock($lock, LOCK_EX);
        clearstatcache(true, $log);
        if (is_file($log)) {
            $file = substr($log, 0, -4) . '.json';
            $rows = [];
            foreach (self::sum(self::stored($file), self::count($log)) as $id => $row) {
                $rows[$id] = [$row['open'], $row['download']];
            }
            $temporary = $file . '.tmp';
            if (false !== @file_put_contents($temporary, json_encode((object) $rows)) && @rename($temporary, $file)) {
                @unlink($log);
            }
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    /** @return array<int, array{open:int, download:int}> */
    private static function count(string $log): array
    {
        $totals = [];
        clearstatcache(true, $log);
        $handle = is_file($log) ? @fopen($log, 'r') : false;
        while ($handle && false !== ($line = fgets($handle))) {
            $id = (int) substr($line, 1);
            $kind = [self::OPEN => 'open', self::DOWNLOAD => 'download'][$line[0]] ?? null;
            if (null !== $kind && $id > 0) {
                $totals[$id] ??= ['open' => 0, 'download' => 0];
                $totals[$id][$kind]++;
            }
        }
        if ($handle) {
            fclose($handle);
        }
        return $totals;
    }

    /** @return array<int, array{open:int, download:int}> */
    private static function stored(string $file): array
    {
        $rows = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $totals = [];
        foreach (is_array($rows) ? $rows : [] as $id => $row) {
            $totals[(int) $id] = ['open' => (int) ($row[0] ?? 0), 'download' => (int) ($row[1] ?? 0)];
        }
        return $totals;
    }

    /**
     * @param array<int, array{open:int, download:int}> $a
     * @param array<int, array{open:int, download:int}> $b
     * @return array<int, array{open:int, download:int}>
     */
    private static function sum(array $a, array $b): array
    {
        foreach ($b as $id => $row) {
            $a[$id] = [
                'open' => ($a[$id]['open'] ?? 0) + $row['open'],
                'download' => ($a[$id]['download'] ?? 0) + $row['download'],
            ];
        }
        return $a;
    }

    private function month(): string
    {
        return ($this->now ?? new \DateTimeImmutable())->format('Y-m');
    }
}
