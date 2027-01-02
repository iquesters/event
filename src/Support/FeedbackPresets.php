<?php

namespace Iquesters\Event\Support;

use Iquesters\Event\Models\Event;
use Iquesters\Event\Models\EventFeedbackForm;
use Iquesters\Event\Models\EventFeedbackQuestion;

/**
 * Starting questions by event type (admins change them afterwards).
 * Each: [type, title].
 */
class FeedbackPresets
{
    /** How many questions we recommend: people leave long forms unfinished. */
    public const RECOMMENDED = 7;

    private const COMMON_END = [
        [EventFeedbackQuestion::TYPE_YES_NO, 'Would you come to the next one?'],
        [EventFeedbackQuestion::TYPE_TEXT, 'Anything we should do better?'],
    ];

    public static function for(?string $type): array
    {
        $specific = match (strtolower((string) $type)) {
            'reunion', 'meet-up' => [
                [EventFeedbackQuestion::TYPE_RATING, 'How was the event overall?'],
                [EventFeedbackQuestion::TYPE_RATING, 'Venue and arrangements'],
                [EventFeedbackQuestion::TYPE_RATING, 'Food and refreshments'],
                [EventFeedbackQuestion::TYPE_RATING, 'Chances to meet old friends'],
            ],
            'seminar', 'workshop' => [
                [EventFeedbackQuestion::TYPE_RATING, 'How was the session overall?'],
                [EventFeedbackQuestion::TYPE_RATING, 'Speakers'],
                [EventFeedbackQuestion::TYPE_RATING, 'How useful was the content?'],
                [EventFeedbackQuestion::TYPE_RATING, 'Venue and arrangements'],
            ],
            'sports', 'cultural' => [
                [EventFeedbackQuestion::TYPE_RATING, 'How was the event overall?'],
                [EventFeedbackQuestion::TYPE_RATING, 'Organisation and timing'],
                [EventFeedbackQuestion::TYPE_RATING, 'Venue and arrangements'],
            ],
            default => [
                [EventFeedbackQuestion::TYPE_RATING, 'How was the event overall?'],
                [EventFeedbackQuestion::TYPE_RATING, 'Venue and arrangements'],
                [EventFeedbackQuestion::TYPE_RATING, 'Organisation'],
            ],
        };

        return [...$specific, ...self::COMMON_END];
    }

    /** Feedback is switched on: a first form, with the questions of the event's type (only when it has no form). */
    public static function apply(Event $event): void
    {
        if ($event->feedbackForms()->exists()) {
            return;
        }

        $form = $event->feedbackForms()->create(['title' => EventFeedbackForm::FIRST_TITLE, 'status' => EventFeedbackForm::OPEN, 'sort' => 10]);
        self::fill($form->setRelation('event', $event));
    }

    /** Give a form its event type's questions (only when it has none). */
    public static function fill(EventFeedbackForm $form): void
    {
        if (! $form->questions()->exists()) {
            $form->questions()->createMany(self::rows($form->event));
        }
    }

    /** @return list<array<string, mixed>> the questions of the event's type, as rows */
    public static function rows(Event $event): array
    {
        return array_map(fn (array $question, int $i) => [
            'event_id' => $event->id,
            'type' => $question[0],
            'rating_style' => $question[0] === EventFeedbackQuestion::TYPE_RATING ? RatingStyle::STARS : null,
            'title' => $question[1],
            // Ratings and yes / no are quick: required; text stays optional.
            'required' => $question[0] !== EventFeedbackQuestion::TYPE_TEXT,
            'sort' => ($i + 1) * 10,
        ], $questions = self::for($event->type), array_keys($questions));
    }
}
