<?php

namespace Iquesters\Event\Support;

use Iquesters\Event\Models\EventFeedbackQuestion;

/**
 * How a rating question looks (its column rating_style), chosen by the organiser for each question.
 * The answer is 1 to 5 in every look, so results stay right when the look is changed.
 */
final class RatingStyle
{
    public const STARS = 'stars';

    public const EMOJI = 'emoji';

    public const NUMBERS = 'numbers';

    public const WORDS = 'words';

    public const ALL = [self::STARS, self::EMOJI, self::NUMBERS, self::WORDS];

    /** The faces of each rating: the first one on forms and results, all of them in turn on the hall screen. */
    public const FACES = [1 => ['😡'], 2 => ['🙁'], 3 => ['😐'], 4 => ['🙂', '😊', '😄'], 5 => ['😍', '🤩', '😆']];

    private const WORDINGS = [1 => 'Poor', 2 => 'Fair', 3 => 'Good', 4 => 'Very good', 5 => 'Excellent'];

    /** A rating in its look: ★★★★☆, 🙂, 4 or Very good. */
    public static function label(string $style, int $rating): string
    {
        return match ($style) {
            self::EMOJI => self::FACES[$rating][0] ?? (string) $rating,
            self::NUMBERS => (string) $rating,
            self::WORDS => self::WORDINGS[$rating] ?? (string) $rating,
            default => str_repeat('★', $rating).str_repeat('☆', max(0, 5 - $rating)),
        };
    }

    /**
     * "Answer" on the Questions page: a rating in each look, yes / no, text. A question's kind and
     * look are chosen together, as one value (answer() and columns() go between it and the columns).
     *
     * @return array<string, string> value => label
     */
    public static function answers(): array
    {
        return [
            self::value(self::STARS) => 'Rating: stars',
            self::value(self::EMOJI) => 'Rating: emoji',
            self::value(self::NUMBERS) => 'Rating: numbers (1 to 5)',
            self::value(self::WORDS) => 'Rating: words (Poor to Excellent)',
            EventFeedbackQuestion::TYPE_YES_NO => 'Yes / no',
            EventFeedbackQuestion::TYPE_TEXT => 'Text',
        ];
    }

    public static function answer(EventFeedbackQuestion $question): string
    {
        return $question->type === EventFeedbackQuestion::TYPE_RATING ? self::value($question->ratingStyle()) : $question->type;
    }

    /** @return array{type: string, rating_style: string|null} "rating" alone (a page opened before this version): stars */
    public static function columns(string $answer): array
    {
        [$type, $style] = explode('.', $answer, 2) + [1 => null];

        return ['type' => $type, 'rating_style' => $type === EventFeedbackQuestion::TYPE_RATING ? ($style ?? self::STARS) : null];
    }

    private static function value(string $style): string
    {
        return EventFeedbackQuestion::TYPE_RATING.'.'.$style;
    }
}
