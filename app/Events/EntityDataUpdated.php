<?php

namespace App\Events;

use App\AttributeValue;
use App\Entity;
use App\User;
use Illuminate\Support\Carbon;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
// use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

class EntityDataUpdated implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    /**
     * Only what listeners use, as plain arrays: the import sends one event
     * per updated entity. With models, each queued event would load the
     * entity and user again (SerializesModels) and serialize the entity
     * with its parent ids, parent names and attribute links, which took
     * most of the time of an import that updates many entities.
     */
    public array $entity;
    public array $user;

    /**
     * The changed attribute values, each with its serialized 'value',
     * in the shape the AttributeValueCreated/Updated events use.
     */
    public array $attributeValues = [];

    /**
     * @param array<\App\AttributeValue|array> $attributeValues models, or
     *        arrays already described by describe()
     */
    public function __construct(Entity $entity, User $user, array $attributeValues = [])
    {
        $this->entity = $entity->only(['id', 'name', 'entity_type_id']);
        $this->user = $user->only(['id', 'name', 'nickname']);
        $this->attributeValues = array_map(
            fn($attributeValue) => $attributeValue instanceof AttributeValue ? self::describe($attributeValue) : $attributeValue,
            $attributeValues
        );
    }

    /**
     * What the event sends of an attribute value.
     */
    public static function describe(AttributeValue $attributeValue): array {
        return [
            'attributeValue' => [
                ...$attributeValue->only(['id', 'entity_id', 'attribute_id', 'certainty', 'user_id']),
                'created_at' => self::dateToJson($attributeValue, 'created_at'),
                'updated_at' => self::dateToJson($attributeValue, 'updated_at'),
            ],
            'value' => $attributeValue->getValue(),
        ];
    }

    /** @var array<string, string> stored date => JSON date */
    private static array $jsonDates = [];

    /**
     * A date as the JSON string it is sent as. The import describes every
     * value it writes and keeps them until the commit, as strings they take
     * far less memory than Carbon objects. Most share the same few dates,
     * so the formatting is done once per date.
     */
    private static function dateToJson(AttributeValue $attributeValue, string $key): ?string {
        $raw = $attributeValue->getAttributes()[$key] ?? null;
        if($raw === null) {
            return null;
        }
        $rawKey = $raw instanceof \DateTimeInterface ? $raw->format('Y-m-d H:i:s.u e') : (string) $raw;
        if(!isset(self::$jsonDates[$rawKey])) {
            if(count(self::$jsonDates) >= 1000) {
                self::$jsonDates = [];
            }
            self::$jsonDates[$rawKey] = Carbon::instance($attributeValue->getAttribute($key))->toJSON();
        }
        return self::$jsonDates[$rawKey];
    }

    /**
     * Get the channels the event should broadcast on.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new PresenceChannel('room.entity.' . $this->entity['id']),
            // new PrivateChannel('channel.entity'),
        ];
    }
}
