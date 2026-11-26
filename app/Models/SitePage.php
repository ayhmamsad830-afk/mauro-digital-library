<?php

declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use App\Core\Translator;

/**
 * Owner-written text for the About / Privacy / Terms / Copyright pages (table `site_pages`),
 * one row per page and language. No row = the built-in default text from the language files.
 *
 * Body markup is deliberately tiny and always escaped (never HTML):
 *   "## Heading"          → section heading
 *   "- item"              → bullet list item (consecutive lines form one list)
 *   blank line            → new paragraph; single line breaks are kept inside a paragraph
 */
final class SitePage
{
    public const KEYS = ['about', 'privacy', 'terms', 'copyright'];
    public const LOCALES = ['ar', 'en'];
    public const TITLE_MAX = 200;
    public const BODY_MAX = 50000;

    /** Built-in legal pages: number of sections in the language files. */
    private const LEGAL_SECTIONS = ['privacy' => 4, 'terms' => 4, 'copyright' => 3];

    public static function valid(string $key): bool
    {
        return in_array($key, self::KEYS, true);
    }

    /** Public URL of a page. */
    public static function url(string $key): string
    {
        return $key === 'about' ? route('about') : route('pages.' . $key);
    }

    /** @return array{title:string, body:string, updated_at:string}|null custom text, or null (default / DB unavailable) */
    public static function custom(string $key, string $locale): ?array
    {
        try {
            $row = Database::first('SELECT title, body, updated_at FROM site_pages WHERE page_key = :k AND locale = :l', ['k' => $key, 'l' => $locale]);
        } catch (\Throwable) {
            return null; // demo mode / no DB / table not migrated yet: built-in text
        }
        return $row ? ['title' => (string) $row['title'], 'body' => (string) $row['body'], 'updated_at' => (string) $row['updated_at']] : null;
    }

    public static function save(string $key, string $locale, string $title, string $body, int $adminId): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $p = ['k' => $key, 'l' => $locale, 't' => $title, 'b' => $body, 'a' => $adminId, 'u' => $now];
        $exists = Database::scalar('SELECT 1 FROM site_pages WHERE page_key = :k AND locale = :l', ['k' => $key, 'l' => $locale]);
        Database::query($exists
            ? 'UPDATE site_pages SET title = :t, body = :b, updated_by = :a, updated_at = :u WHERE page_key = :k AND locale = :l'
            : 'INSERT INTO site_pages (page_key, locale, title, body, updated_by, updated_at) VALUES (:k, :l, :t, :b, :a, :u)', $p);
    }

    public static function reset(string $key, string $locale): void
    {
        Database::query('DELETE FROM site_pages WHERE page_key = :k AND locale = :l', ['k' => $key, 'l' => $locale]);
    }

    /** Default title, in the same words the built-in page uses. */
    public static function defaultTitle(string $key, string $locale): string
    {
        return $key === 'about'
            ? Translator::get('about.title', ['brand' => brand_name($locale)], $locale)
            : Translator::get("pages.$key.title", [], $locale);
    }

    /** Built-in text converted to the editing markup, so the owner starts from what visitors see today. */
    public static function defaultBody(string $key, string $locale): string
    {
        $t = static fn (string $k) => Translator::get($k, ['brand' => brand_name($locale)], $locale);
        if ($key === 'about') {
            return implode("\n\n", [
                $t('about.lead'),
                '## ' . $t('about.what_title') . "\n\n" . $t('about.what_text'),
                '## ' . $t('about.reading_title') . "\n\n" . $t('about.reading_text'),
                '## ' . $t('about.features_title') . "\n\n" . implode("\n", array_map(static fn ($f) => '- ' . $t("about.feature_$f"), ['browse', 'preview', 'library', 'reviews'])),
                '## ' . $t('about.values_title') . "\n\n" . implode("\n", array_map(static fn ($v) => '- ' . $t("about.value_$v"), ['rights', 'privacy', 'access'])),
            ]);
        }
        $parts = [$t("pages.$key.intro")];
        for ($i = 1; $i <= self::LEGAL_SECTIONS[$key]; $i++) {
            $parts[] = '## ' . $t("pages.$key.s{$i}_title") . "\n\n" . $t("pages.$key.s{$i}_text");
        }
        return implode("\n\n", $parts);
    }

    /**
     * Parse the markup into blocks for the view (text stays raw here; the view escapes it).
     * @return list<array{type:'h'|'p'|'ul', text?:string, items?:list<string>}>
     */
    public static function blocks(string $body): array
    {
        $blocks = [];
        $para = [];
        $list = [];
        $flushPara = static function () use (&$para, &$blocks): void {
            if ($para) {
                $blocks[] = ['type' => 'p', 'text' => implode("\n", $para)];
                $para = [];
            }
        };
        $flushList = static function () use (&$list, &$blocks): void {
            if ($list) {
                $blocks[] = ['type' => 'ul', 'items' => $list];
                $list = [];
            }
        };
        foreach (preg_split('/\R/u', str_replace("\r\n", "\n", $body)) ?: [] as $line) {
            $trim = trim($line);
            if ($trim === '') {
                $flushPara();
                $flushList();
            } elseif (preg_match('/^#{2,3}\s+(.+)$/u', $trim, $m)) {
                $flushPara();
                $flushList();
                $blocks[] = ['type' => 'h', 'text' => trim($m[1])];
            } elseif (preg_match('/^[-•*]\s+(.+)$/u', $trim, $m)) {
                $flushPara();
                $list[] = trim($m[1]);
            } else {
                $flushList();
                $para[] = $trim;
            }
        }
        $flushPara();
        $flushList();
        return $blocks;
    }

    /** First paragraph, for the meta description. */
    public static function summary(string $body, int $max = 160): string
    {
        foreach (self::blocks($body) as $b) {
            if ($b['type'] === 'p') {
                $text = preg_replace('/\s+/u', ' ', $b['text']) ?? '';
                return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)) . '…' : $text;
            }
        }
        return '';
    }
}
