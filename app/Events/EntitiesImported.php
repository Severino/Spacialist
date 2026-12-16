<?php

namespace App\Events;

use App\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Sent once after an import created entities, instead of one EntityCreated
 * per entity. Clients reload the children of the affected parents.
 */
class EntitiesImported implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param array<int, array{parent_id: ?int, count: int}> $parents
     */
    public function __construct(
        public User $user,
        public int $entity_type_id,
        public int $count,
        public array $parents,
    )
    {
    }

    /**
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('channel.system'),
        ];
    }
}
