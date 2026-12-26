<?php // app/src/Import/OtwArchiveMapper.php
namespace App\Import;

/** Pure mapping from OTW Archive values to Kiption's: no database, no files. */
final class OtwArchiveMapper
{
    /** Kiption ladder label for each OTW rating tag, mildest first. */
    private const RATINGS = [
        'General Audiences' => 'General', 'Teen And Up Audiences' => 'Teen',
        'Mature' => 'Mature', 'Explicit' => 'Explicit',
    ];

    /** Tag types that become Kiption tags; Rating, Fandom, and Character have
     *  their own homes, and the rest (Media, Banned) have none. */
    private const TAG_TYPES = [
        'ArchiveWarning' => 'warning', 'Category' => 'category',
        'Relationship' => 'relationship', 'Freeform' => 'freeform',
    ];

    /** @param list<string> $names a work's rating tags
     *  @return string the strictest ladder label, or 'Unrated' */
    public static function rating(array $names): string
    {
        $found = 'Unrated';
        foreach (self::RATINGS as $otw => $label) {
            if (in_array($otw, $names, true)) $found = $label;
        }
        return $found;
    }

    public static function tagType(string $otwType): ?string
    {
        return self::TAG_TYPES[$otwType] ?? null;
    }

    public static function language(?string $short): string
    {
        $short = trim((string) $short);
        if ($short === '') return \App\Languages::DEFAULT;
        // OTW writes a region without a separator: ptBR
        return preg_replace('/^([a-z]{2,3})[_-]?([A-Z]{2})$/', '$1-$2', $short) ?? $short;
    }

    /** Stored HTML to Kiption markdown. Text with no block markup keeps its
     *  line breaks; http links become https, the only links that render. */
    public static function prose(?string $html): string
    {
        $html = str_replace("\r\n", "\n", trim((string) $html));
        if ($html === '') return '';
        if (preg_match('#<(p|br|div|ul|ol|blockquote|h[1-6]|table)\b#i', $html) !== 1) {
            $html = '<p>' . str_replace(["\n\n", "\n"], ['</p><p>', '<br>'], $html) . '</p>';
        }
        return str_replace('](http://', '](https://', rtrim(HtmlToMarkdown::convert($html)));
    }

    /** Summaries are plain text in Kiption. */
    public static function plain(?string $html, string $ifEmpty = ''): string
    {
        $text = preg_replace('#<(br|/p|/div|/li)\b[^>]*>#i', ' ', (string) $html) ?? '';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        return $text !== '' ? $text : $ifEmpty;
    }

    /** A source timestamp (UTC, no zone) as ISO 8601. */
    public static function date(?string $value, ?string $fallback = null): ?string
    {
        $t = $value === null || $value === '' ? false : strtotime($value . ' UTC');
        return $t === false ? $fallback : gmdate('c', $t);
    }
}
