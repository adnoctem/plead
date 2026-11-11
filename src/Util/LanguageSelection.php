<?php

declare(strict_types=1);

namespace App\Util;

/**
 * One place to normalize and validate the render-language setting.
 *
 * A language value is either a single catalog locale ("de"), a comma
 * separated string ("de,en" - convenient for the CLI and config:set) or a
 * list of locales (["de", "en"]). Internally everything is an ordered,
 * duplicate-free list; the first entry is the primary language.
 */
final class LanguageSelection
{
    /** Letters/digits at the start, then letters/digits/_/- (BCP 47-ish). */
    private const CODE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9_-]*$/';

    /**
     * @return list<string>
     */
    public static function normalize(mixed $value): array
    {
        if (null === $value) {
            return [];
        }

        $items = is_array($value) ? $value : [$value];
        $languages = [];

        foreach ($items as $item) {
            if (!is_string($item)) {
                continue;
            }

            foreach (explode(',', $item) as $part) {
                $part = trim($part);
                if ('' !== $part && !in_array($part, $languages, true)) {
                    $languages[] = $part;
                }
            }
        }

        return $languages;
    }

    /**
     * Whether a config/JSON value has an accepted shape. Empty values are
     * represented by null (or by omitting the key), not by [].
     */
    public static function isValid(mixed $value): bool
    {
        if (null === $value) {
            return true;
        }

        if (is_array($value)) {
            if (!array_is_list($value) || [] === $value) {
                return false;
            }
            $items = $value;
        } elseif (is_string($value)) {
            $items = [$value];
        } else {
            return false;
        }

        foreach ($items as $item) {
            if (!is_string($item)) {
                return false;
            }

            foreach (explode(',', $item) as $part) {
                if (1 !== preg_match(self::CODE_PATTERN, trim($part))) {
                    return false;
                }
            }
        }

        return true;
    }
}
