<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Hashtag parsing shared by the timeline, filters, search hook and future suggestions.
 * A tag is "#" (not preceded by a word character or another #) plus 1-30 letters,
 * numbers, underscores or hyphens.
 */
final class Tags
{
    public const PATTERN = '/(?<![\p{L}\p{N}_#])#([\p{L}\p{N}_-]{1,30})/u';

    /**
     * @return list<string>
     */
    public static function extract(string $content): array
    {
        if (!preg_match_all(self::PATTERN, $content, $matches)) {
            return [];
        }
        $tags = [];
        foreach ($matches[1] as $tag) {
            $tags[mb_strtolower($tag, 'UTF-8')] = $tag;
        }
        return array_values($tags);
    }

    public static function contains(string $content, string $tag): bool
    {
        $needle = mb_strtolower($tag, 'UTF-8');
        foreach (self::extract($content) as $existing) {
            if (mb_strtolower($existing, 'UTF-8') === $needle) {
                return true;
            }
        }
        return false;
    }

    public static function isValid(string $tag): bool
    {
        return (bool) preg_match('/^[\p{L}\p{N}_-]{1,30}$/u', $tag);
    }

    /**
     * Normalize a user supplied tag filter ("#php" or " php "), returns null when invalid.
     */
    public static function normalizeFilter(?string $tag): ?string
    {
        if ($tag === null) {
            return null;
        }
        $tag = trim($tag);
        if (str_starts_with($tag, '#')) {
            $tag = substr($tag, 1);
        }
        if ($tag === '' || !self::isValid($tag)) {
            return null;
        }
        return $tag;
    }

    /**
     * Render plain text content for M1: escape everything, keep line breaks and turn
     * hashtags into links. (The CommonMark pipeline arrives in M2.)
     */
    public static function renderPlain(string $content): string
    {
        preg_match_all(self::PATTERN, $content, $matches, PREG_OFFSET_CAPTURE);
        $out = '';
        $pos = 0;
        foreach ($matches[0] as $i => $match) {
            $full = $match[0];
            $offset = $match[1];
            if ($offset > $pos) {
                $out .= self::escape(substr($content, $pos, $offset - $pos));
            }
            $tag = $matches[1][$i][0];
            $href = '/?tag=' . rawurlencode($tag);
            $out .= '<a class="tag-inline" href="' . self::escape($href) . '">#' . self::escape($tag) . '</a>';
            $pos = $offset + strlen($full);
        }
        if ($pos < strlen($content)) {
            $out .= self::escape(substr($content, $pos));
        }
        return nl2br($out, false);
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
