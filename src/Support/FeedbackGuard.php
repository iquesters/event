<?php

namespace Iquesters\Event\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Iquesters\Event\Enums\Module;
use Iquesters\Event\Models\EventFeedbackResponse;
use Iquesters\Foundation\Support\ConfProvider;

/**
 * Anyone can open a feedback form, so also someone who means harm. This keeps them out of other
 * people's answers, and from finding out whose email or mobile has an account here.
 */
final class FeedbackGuard
{
    /** The header with the key of a response that isn't finished yet ("token": the log hides it). */
    public const HEADER = 'X-Feedback-Token';

    /** A field people don't see: only a program fills it in. */
    public const TRAP = 'website';

    /** How long someone may take to finish. */
    public const KEY_HOURS = 24;

    /** How often a response may change its email or mobile. */
    private const CONTACT_CHANGES = 5;

    /** The most one request may hold, in bytes. */
    private const LARGEST = 20 * 1024;

    /** A new response's key, for its visitor only: we keep its hash. */
    public static function newKey(): string
    {
        return Str::random(40);
    }

    public static function hash(string $key): string
    {
        return hash('sha256', $key);
    }

    /** The visitor's own response that isn't finished yet; null also when the key is wrong (nobody learns that it is there). */
    public static function find(Request $request, string $uid): ?EventFeedbackResponse
    {
        $key = (string) $request->header(self::HEADER);
        $response = EventFeedbackResponse::query()->with(['event.organisation', 'form', 'metas', 'user', 'matchedUser'])
            ->where('uid', $uid)->whereNull('completed_at')->where('created_at', '>', now()->subHours(self::KEY_HOURS))->first();
        $hash = (string) $response?->getMeta(EventFeedbackResponse::KEY_HASH);

        return $key !== '' && $hash !== '' && hash_equals($hash, self::hash($key)) ? $response : null;
    }

    /** Is this nothing a person sent: the unseen field filled in, or far too much? */
    public static function refuses(Request $request): bool
    {
        return filled($request->input(self::TRAP)) || strlen($request->getContent()) > self::LARGEST;
    }

    /** May this address still have an email and mobile looked up? Else the name is simply asked. */
    public static function mayLookUp(Request $request): bool
    {
        $most = (int) ConfProvider::from(Module::EVENT)->feedback_lookups_per_hour;

        return $most > 0 && (bool) RateLimiter::attempt('event-feedback-lookups:'.$request->ip(), $most, fn () => true, 3600);
    }

    public static function mayChangeContact(EventFeedbackResponse $response): bool
    {
        return (bool) RateLimiter::attempt('event-feedback-contact:'.$response->id, self::CONTACT_CHANGES, fn () => true, self::KEY_HOURS * 3600);
    }

    /** @return array<string, string> where the request came from, as metas of the response */
    public static function visitor(Request $request): array
    {
        return [
            EventFeedbackResponse::IP_ADDRESS => (string) $request->ip(),
            EventFeedbackResponse::USER_AGENT => mb_substr((string) $request->userAgent(), 0, 1000),
        ];
    }
}
