<?php

namespace App\Import;

use App\Events\EntityImportProgress;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Progress of a running entity import, broadcast to the importing user
 * over websockets (EntityImportProgress on their private channel).
 *
 * Without a running broadcast server the import works as before, the
 * client just sees no progress.
 */
class ImportProgress {

    /** Broadcast at most this often while rows are processed */
    private const SEND_INTERVAL_SECONDS = 0.25;

    private float $startedAt;
    private float $lastSend = 0;
    private bool $broadcasting = true;
    private string $phase = 'importing';
    private int $rows = 0;
    private int $bytes = 0;
    private ?string $error = null;

    public function __construct(
        private string $id,
        private int $userId,
        private int $totalBytes,
    ) {
        $this->startedAt = microtime(true);
        $this->send();
    }

    public static function isValidId(?string $id): bool {
        return isset($id) && preg_match('/^[A-Za-z0-9-]{8,64}$/', $id) === 1;
    }

    public function rows(int $rows, int $bytes): void {
        $this->rows = $rows;
        $this->bytes = $bytes;
        if(microtime(true) - $this->lastSend >= self::SEND_INTERVAL_SECONDS) {
            $this->send();
        }
    }

    /**
     * Phases: importing, saving (after the last row), done, failed
     */
    public function phase(string $phase, ?string $error = null): void {
        $this->phase = $phase;
        $this->error = $error;
        if($phase === 'done') {
            $this->bytes = $this->totalBytes;
        }
        $this->send();
    }

    private function send(): void {
        $this->lastSend = microtime(true);
        if(!$this->broadcasting) {
            return;
        }

        $total = max(1, $this->totalBytes);
        try {
            broadcast(new EntityImportProgress(
                user_id: $this->userId,
                progress_id: $this->id,
                phase: $this->phase,
                rows: $this->rows,
                percent: (int) floor(100 * min($this->bytes, $total) / $total),
                elapsed_ms: (int) round(1000 * (microtime(true) - $this->startedAt)),
                error: $this->error,
            ));
        } catch(Throwable $e) {
            // The progress is optional, the import must not fail because of it
            $this->broadcasting = false;
            Log::warning('Import progress could not be broadcast: ' . $e->getMessage());
        }
    }
}
