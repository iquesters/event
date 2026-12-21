<?php

/*
 * A stand-in for iquesters/notifications, which the event module's tests don't install: it
 * keeps what would be sent, so a test can check which emails go, to whom, with which values.
 * Loaded only by the tests that need it (before the app starts, so the types are registered).
 */

namespace Iquesters\Notifications\Support {
    if (! class_exists(NotificationTypes::class)) {
        class NotificationTypes
        {
            /** @var array<string, array> */
            public static array $types = [];

            public function register(string $key, array $definition): void
            {
                self::$types[$key] = $definition;
            }
        }
    }
}

namespace Iquesters\Notifications {
    if (! class_exists(Notifications::class)) {
        class Notifications
        {
            /** @var array<int, array{type: string, organisation: mixed, recipient: array, variables: array}> */
            public static array $sent = [];

            public static function send(string $type, $organisation, array $recipient, array $variables = [], $ref = null): void
            {
                self::$sent[] = ['type' => $type, 'organisation' => $organisation, 'recipient' => $recipient, 'variables' => $variables];
            }
        }
    }
}
