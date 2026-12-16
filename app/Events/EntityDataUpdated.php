<?php

namespace App\Events;

use App\Entity;
use App\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
// use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class EntityDataUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * Create a new event instance.
     */
    /**
     * The changed attribute values, each with its serialized 'value',
     * in the shape the AttributeValueCreated/Updated events use.
     */
    public array $attributeValues = [];

    /**
     * @param \App\AttributeValue[] $attributeValues
     */
    public function __construct(
        public Entity $entity,
        public User $user,
        array $attributeValues = [],
    )
    {
        $this->entity = $entity;
        $this->user = $user;
        $this->attributeValues = array_map(fn($attributeValue) => [
            'attributeValue' => $attributeValue->only(['id', 'entity_id', 'attribute_id', 'certainty', 'user_id', 'created_at', 'updated_at']),
            'value' => $attributeValue->getValue(),
        ], $attributeValues);
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PresenceChannel('room.entity.' . $this->entity->id),
            // new PrivateChannel('channel.entity'),
        ];
    }
}
