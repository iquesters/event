<?php

namespace Iquesters\Notifications\Support;

use Iquesters\Foundation\Support\Messages;

/**
 * Stand in for iquesters/notifications, which this module doesn't need: the channels an
 * organisation's messages go by. Channels::$on: key => label of those switched on.
 */
class Channels
{
    /** @var array<string, string> */
    public static array $on = [];

    public static function all(): array
    {
        return array_map(fn (string $label) => new class($label)
        {
            public function __construct(private string $label) {}

            public function label(): string
            {
                return $this->label;
            }
        }, ['email' => 'Email', 'whatsapp' => 'WhatsApp']);
    }

    /** Those an organisation can switch on and off. */
    public static function switchable(): array
    {
        return self::all();
    }

    public static function carries(object $channel, array $type): bool
    {
        return true;
    }
}

class SendingRules
{
    /** Messages to everyone wait until there is a queue. */
    public static bool $waits = false;

    public static function waitsForQueue(?array $type): bool
    {
        return self::$waits;
    }

    public static function off(string $type, string $channel, ?int $organisationId): ?string
    {
        return isset(Channels::$on[$channel]) ? null : 'Switched off.';
    }
}

class NotificationTypes
{
    public function get(string $type): ?array
    {
        return Messages::get($type);
    }
}

class Preview
{
    /** The declared wording with these values: the email not escaped (the page shows it in a frame), WhatsApp's html escaped, as in the module. */
    public static function of(string $type, ?int $organisationId, array $values, ?string $name = null): array
    {
        $message = Messages::get($type);
        $filled = fn (string $text) => preg_replace_callback('/{{(\w+)(?:\|formatted)?}}/', fn (array $m) => (string) ($values[$m[1]] ?? ''), $text);

        return [
            'email' => ['subject' => $filled($message['email']['subject']), 'html' => $filled($message['email']['body'])],
            'whatsapp' => ['text' => $text = $filled($message['short']['from']).': '.$filled($message['short']['text']), 'html' => e($text)],
        ];
    }
}
