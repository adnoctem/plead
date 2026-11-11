<?php

declare(strict_types=1);

namespace App\Template;

/**
 * The configurable department vocabulary. Entries are locale maps such as
 * `{de: Verkauf, en: Sales}`; the German label is the canonical key because
 * directory exports can only provide one language. Adding a department means
 * appending one map - there is no separate static key to keep in sync.
 */
final class DepartmentLabels
{
    /** @param list<array<string, string>> $entries */
    public function __construct(private readonly array $entries) {}

    /** @return list<array<string, string>> */
    public function all(): array
    {
        return $this->entries;
    }

    /**
     * Find the entry whose German label matches the value from the inbox data.
     * Matching is trimmed and case-insensitive so stray whitespace or casing
     * from a directory export does not lose the English label.
     *
     * @return null|array<string, string>
     */
    public function find(string $german): ?array
    {
        $needle = self::key($german);
        if ('' === $needle) {
            return null;
        }

        foreach ($this->entries as $entry) {
            $label = $entry['de'] ?? null;
            if (is_string($label) && self::key($label) === $needle) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Validate the `template.departments` shape: a list of non-empty
     * locale-string maps, each with a unique non-empty `de` label.
     */
    public static function isValid(mixed $value): bool
    {
        if (!is_array($value) || !array_is_list($value)) {
            return false;
        }

        $seen = [];

        foreach ($value as $entry) {
            if (!is_array($entry) || [] === $entry || array_is_list($entry)) {
                return false;
            }

            $german = $entry['de'] ?? null;
            if (!is_string($german) || '' === trim($german)) {
                return false;
            }

            $key = self::key($german);
            if (isset($seen[$key])) {
                return false;
            }
            $seen[$key] = true;

            foreach ($entry as $locale => $label) {
                if (!is_string($locale) || '' === trim($locale)) {
                    return false;
                }
                if (!is_string($label) || '' === trim($label)) {
                    return false;
                }
            }
        }

        return true;
    }

    private static function key(string $value): string
    {
        return mb_strtolower(trim($value));
    }
}
