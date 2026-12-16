<?php

namespace App\Import;

use Illuminate\Support\Facades\Cache;

/**
 * Progress of a running entity import, kept in the cache so the client can
 * poll it from a second request while the import request is still running.
 *
 * Needs a cache store that is shared between requests (file, redis,
 * database, ...). With the 'array' store the client just sees no progress.
 */
class ImportProgress {

    public const TTL_SECONDS = 3600;
    /** Write at most this often while rows are processed */
    private const WRITE_INTERVAL_SECONDS = 0.25;

    private float $startedAt;
    private float $lastWrite = 0;
    private array $state;

    public function __construct(
        private string $id,
        private int $userId,
        int $totalBytes,
    ) {
        $this->startedAt = microtime(true);
        $this->state = [
            'phase' => 'importing',
            'rows' => 0,
            'bytes' => 0,
            'total_bytes' => $totalBytes,
            'percent' => 0,
            'error' => null,
        ];
        $this->write();
    }

    public static function isValidId(?string $id): bool {
        return isset($id) && preg_match('/^[A-Za-z0-9-]{8,64}$/', $id) === 1;
    }

    public static function key(int $userId, string $id): string {
        return "entity-import-progress:$userId:$id";
    }

    public static function get(int $userId, string $id): ?array {
        return Cache::get(self::key($userId, $id));
    }

    public function rows(int $rows, int $bytes): void {
        $this->state['rows'] = $rows;
        $this->state['bytes'] = $bytes;
        if(microtime(true) - $this->lastWrite >= self::WRITE_INTERVAL_SECONDS) {
            $this->write();
        }
    }

    /**
     * Phases: importing, saving (final write after the last row), done, failed
     */
    public function phase(string $phase, ?string $error = null): void {
        $this->state['phase'] = $phase;
        $this->state['error'] = $error;
        if($phase === 'done') {
            $this->state['bytes'] = $this->state['total_bytes'];
        }
        $this->write();
    }

    private function write(): void {
        $total = max(1, $this->state['total_bytes']);
        $this->state['percent'] = (int) floor(100 * min($this->state['bytes'], $total) / $total);
        $this->state['elapsed_ms'] = (int) round(1000 * (microtime(true) - $this->startedAt));
        Cache::put(self::key($this->userId, $this->id), $this->state, self::TTL_SECONDS);
        $this->lastWrite = microtime(true);
    }
}
