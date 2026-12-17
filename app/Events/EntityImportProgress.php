<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Progress of a running entity import, sent to the importing user only.
 *
 * Broadcast right away (not queued and not after commit): the import runs
 * inside one transaction, and the progress has to arrive while it runs.
 * It carries no data of the import, so nothing leaks from a rollback.
 */
class EntityImportProgress implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    public function __construct(
        public int $user_id,
        public string $progress_id,
        public string $phase,
        public int $rows,
        public int $percent,
        public int $elapsed_ms,
        public ?string $error = null,
    )
    {
    }

    /**
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("App.User.{$this->user_id}"),
        ];
    }
}
