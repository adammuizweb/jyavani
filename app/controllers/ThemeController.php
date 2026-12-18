<?php
// controllers/ThemeController.php

class ThemeController
{
    /**
     * Render a "theme" type post.
     *
     * Theme posts are experimental layout containers.
     * They do NOT participate in:
     * - slot system
     * - theme engine
     * - default theme fallback
     *
     * Source of truth: database only.
     */
    public static function renderTheme(array $themeData, ?string $canonicalPath = null)
    {
        $pdo = $GLOBALS['pdo'] ?? null;
        if ($pdo instanceof PDO) {
            $canonicalPath ??= function_exists('get_post_permalink')
                ? get_post_permalink($themeData)
                : '/' . rawurlencode((string)($themeData['slug'] ?? '')) . '/';
        }

        // (Opsional tapi aman) pastikan helper tersedia jika kamu pakai render_custom_post_template + shortcode
        $root = realpath(__DIR__ . '/..');
        if ($root) {
            $btTheme = $root . '/bootstrap_theme.php';
            if (is_file($btTheme)) require_once $btTheme;

            $th = $root . '/../cfg/helpers/theme_helper.php';
            if (!function_exists('render_custom_post_template') && is_file($th)) require_once $th;

            $wh = $root . '/../cfg/helpers/widget_helper.php';
            if (!function_exists('render_widget') && is_file($wh)) require_once $wh;
        }

        // Lets extensions supply request-specific theme data before it is rendered.
        if (function_exists('apply_filters')) {
            $filtered = apply_filters('theme_post_data', $themeData, $GLOBALS['pdo'] ?? null);
            if (is_array($filtered)) $themeData = $filtered;
        }
        if ($pdo instanceof PDO) {
            $frontendContentView = frontend_entity_viewed_notify($pdo, $themeData, 'post', 'theme', 'single.theme', $canonicalPath);
        }

        $vars = [
            'post'         => $themeData,
            'page'         => $themeData,
            'site_context' => 'theme',
            'page_title'   => $themeData['title'] ?? 'Theme',
        ];

        $content_html = '';

        // 1) Render DB template (preferred)
        if (!empty($themeData['content']) && function_exists('render_custom_post_template')) {
            try {
                $rendered = render_custom_post_template($themeData, $vars);
                if (trim($rendered) !== '') {
                    $content_html = $rendered;
                }
            } catch (Throwable $e) {
                error_log("[ThemeController::renderTheme] render_custom_post_template error: " . $e->getMessage());
            }
        }

        // 2) Raw DB content fallback
        if (trim($content_html) === '') {
            $content_html =
                '<article>' .
                '<h1>' . htmlspecialchars($themeData['title'] ?? 'Theme', ENT_QUOTES, 'UTF-8') . '</h1>' .
                ($themeData['content'] ?? '') .
                '</article>';
        }

        // canonical (optional but consistent)
        $siteOrigin = function_exists('app_site_origin') ? app_site_origin() : 'http://localhost';
        $canonical_url = $siteOrigin . (function_exists('get_post_permalink') ? get_post_permalink($themeData) : '/' . rawurlencode($themeData['slug'] ?? '') . '/');

        // expose to layout
        $page_title = $vars['page_title'];
        $context_for_layout = 'theme';
        // Expose the post so layout.php's apply_filters('post_content', ..., $post)
        // receives the id — plugins (e.g. Jy Builder) key off it to render live layouts.
        $post = $themeData;

        // ==============================
        // LAYOUT OVERRIDE (INI TEMPATNYA)
        // ==============================
        // Default layout policy di layout.php:
        // - homepage: full width + sidebar off
        // - selain homepage: container + sidebar on
        //
        // Kalau theme-page kamu mau beda, set di sini:

        $themeLayout = [
            'layout_full_width' => true,
            'enable_sidebar' => false,
            'sidebar_position' => 'left',
        ];
        if (!empty($themeData['meta'])) {
            $meta = is_array($themeData['meta'])
                ? $themeData['meta']
                : json_decode((string)$themeData['meta'], true);
            if (is_array($meta)) {
                if (array_key_exists('layout_full_width', $meta)) $themeLayout['layout_full_width'] = (bool)$meta['layout_full_width'];
                if (array_key_exists('enable_sidebar', $meta)) $themeLayout['enable_sidebar'] = (bool)$meta['enable_sidebar'];
                if (!empty($meta['sidebar_position'])) {
                    $pos = strtolower(trim((string)$meta['sidebar_position']));
                    if (in_array($pos, ['left', 'right'], true)) $themeLayout['sidebar_position'] = $pos;
                }
            }
        }
        if (function_exists('apply_filters')) {
            $filteredThemeLayout = apply_filters('theme_layout_options', $themeLayout, $themeData, $GLOBALS['pdo'] ?? null);
            if (is_array($filteredThemeLayout)) $themeLayout = array_merge($themeLayout, $filteredThemeLayout);
        }

        $layout_full_width = (bool)$themeLayout['layout_full_width'];
        $enable_sidebar = (bool)$themeLayout['enable_sidebar'];
        $sidebar_position = in_array($themeLayout['sidebar_position'] ?? '', ['left', 'right'], true)
            ? (string)$themeLayout['sidebar_position']
            : 'left';

        // layout.php akan bootstrap lagi, tapi require_once aman.
        require __DIR__ . '/../layout.php';
        exit;
    }
}
