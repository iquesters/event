<?php

namespace Iquesters\Event\Support;

/** How a declared message can go out for an organisation now, asked of iquesters/notifications (by name: this module works without it). */
final class MessageChannels
{
    private const CHANNELS = 'Iquesters\Notifications\Support\Channels';

    private const RULES = 'Iquesters\Notifications\Support\SendingRules';

    private const TYPES = 'Iquesters\Notifications\Support\NotificationTypes';

    /** Messages to everyone go out only with the platform's queue (notifications, setting use_queue): without it no organisation can switch one on. */
    public static function waitForQueue(string $message): bool
    {
        return ($type = self::type($message)) !== null && (self::RULES)::waitsForQueue($type);
    }

    /** @return list<array{key: string, label: string, off: ?string}> off: why the message can't go by it now */
    public static function of(string $message, ?int $organisationId): array
    {
        $type = self::type($message);
        if ($type === null || self::waitForQueue($message)) {
            return [];
        }

        $channels = [];
        foreach ((self::CHANNELS)::switchable() as $key => $channel) {
            if ((self::CHANNELS)::carries($channel, $type)) {
                $channels[] = ['key' => $key, 'label' => $channel->label(), 'off' => (self::RULES)::off($message, $key, $organisationId)];
            }
        }

        return $channels;
    }

    /** The message, as iquesters/notifications knows it; null without that module. */
    private static function type(string $message): ?array
    {
        return class_exists(self::CHANNELS) && class_exists(self::RULES) && class_exists(self::TYPES) ? app(self::TYPES)->get($message) : null;
    }
}
