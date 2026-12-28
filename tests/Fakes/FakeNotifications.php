<?php

namespace Iquesters\Event\Tests\Fakes;

use Iquesters\Foundation\Support\Hook;
use Iquesters\Foundation\Support\Messages;

/**
 * A stand-in for iquesters/notifications, which the event module's tests don't install: it
 * hears every hook, as that module does, and keeps the messages it would send, so a test can
 * check which go, to whom, with which values. A test without it runs as an app without
 * notifications.
 */
class FakeNotifications
{
    /** @var list<array{type: string, organisation: mixed, recipient: array, variables: array}> */
    public static array $sent = [];

    /** @var list<array{hook: string, data: array}> every hook fired, with its data */
    public static array $hooks = [];

    /** Once the app is there: listens for this test only. */
    public static function listen(): void
    {
        self::$sent = self::$hooks = [];
        Hook::listen('*', function ($subject, array $data, string $hook) {
            self::$hooks[] = ['hook' => $hook, 'data' => $data];
            foreach (Messages::on($hook) as $key => $message) {
                if ($message['when'] && ! $message['when']($subject, $data)) {
                    continue;
                }
                $people = $message['to']($subject, $data);
                foreach (is_array($people) && ! array_is_list($people) ? [$people] : $people as $person) {
                    self::$sent[] = [
                        'type' => $key,
                        'organisation' => $message['organisation'] ? $message['organisation']($subject, $data) : $subject->organisation_id,
                        'recipient' => $person,
                        'variables' => $message['values']($subject, $data, $person),
                    ];
                }
            }
        });
    }
}
