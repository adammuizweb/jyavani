<?php
declare(strict_types=1);

// Metadata is text. Never render executable templates, expand widgets or fetch images.
function social_excerpt(string $html): string
{
    $html = preg_replace('~<\?(?:php\b|=)?[\s\S]*?(?:\?>|\z)|<!--[\s\S]*?(?:-->|\z)|<(script|style|template|noscript|svg)\b[^>]*>[\s\S]*?(?:</\1\s*>|\z)~i', ' ', $html) ?? '';
    $html = preg_replace('~</?(?:address|article|aside|blockquote|br|div|figcaption|h[1-6]|hr|li|p|section|td|th|tr|ul|ol)\b[^>]*>~i', ' ', $html) ?? '';
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('~\[\[\s*widget:[\s\S]*?\]\]|\[/?(?:post_cat_shortcode|private_pdf|private_file|protected_file|video)\b[^\]]*\]~i', ' ', $text) ?? '';
    $text = trim(preg_replace('/[\s\p{Z}\x{200B}\x{FEFF}]+/u', ' ', $text) ?? '');
    return mb_strlen($text, 'UTF-8') > 160 ? mb_substr($text, 0, 157, 'UTF-8') . '...' : $text;
}

function social_description(array $post, string $siteDescription, bool $allowCustom): string
{
    if ($allowCustom) {
        $meta = $post['meta'] ?? [];
        if (is_string($meta)) $meta = json_decode($meta, true);
        $custom = $meta['meta_tags']['description'] ?? null;
        if (is_string($custom) && trim($custom) !== '') return trim($custom);
    }
    $text = social_excerpt((string)($post['content'] ?? ''));
    return $text !== '' ? $text : trim($siteDescription);
}

function social_image_url(string $value, string $origin): string
{
    $value = trim($value);
    if ($value === '' || preg_match('~[\x00-\x20\x7f\\\\]~', $value) || str_starts_with($value, '//')) return '';
    if (str_starts_with($value, '/')) $value = rtrim($origin, '/') . $value;
    if (!filter_var($value, FILTER_VALIDATE_URL)) return '';
    $parts = parse_url($value);
    if (!in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
        || empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) return '';
    return $value;
}
