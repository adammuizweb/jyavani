<?php
require_once __DIR__ . '/editor_form.php';

/**
 * Normalisasi link di HTML:
 * - Biarkan fragment-only (href="#...") apa adanya
 * - Biarkan mailto:, tel:, data:, javascript:
 * - Jika ada scheme tetapi tidak ada host dan ada fragment (contoh: https://#frag) -> ubah jadi "#frag"
 * - Jika seperti domain tanpa scheme (contoh: "google.com" atau "example.com/path") -> prepend "https://"
 * - Biarkan path relatif (/foo, ./bar, ?q=...) apa adanya
 */
if (!function_exists('normalize_links_in_html')) {
    function normalize_links_in_html(string $html): string {
        if (trim($html) === '') return $html;
        if (function_exists('cms_strip_html_xml_preamble')) {
            $html = cms_strip_html_xml_preamble($html);
        }

        // supress warnings
        libxml_use_internal_errors(true);

        $doc = new DOMDocument();

        // Prefix encoding supaya karakter UTF-8 terjaga
        $loaded = $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        if (!$loaded) {
            // fallback: kembalikan original jika parsing gagal
            return $html;
        }

        $xpath = new DOMXPath($doc);
        foreach ($xpath->query('//processing-instruction()') as $instruction) {
            $instruction->parentNode?->removeChild($instruction);
        }

        foreach ($doc->getElementsByTagName('a') as $a) {
            $href = $a->getAttribute('href');
            if ($href === null) continue;
            $href = trim($href);
            if ($href === '') {
                // kosongkan href jika kosong
                $a->removeAttribute('href');
                continue;
            }

            // fragment-only: #foo -> biarkan
            if (strpos($href, '#') === 0) {
                continue;
            }

            // skema yang harus dibiarkan
            if (preg_match('#^(mailto:|tel:|javascript:|data:)#i', $href)) {
                continue;
            }

            // protocol-relative //example.com -> biarkan
            if (strpos($href, '//') === 0) {
                continue;
            }

            // jika sudah ada scheme (http://, https://, ftp://, dsb)
            if (preg_match('#^[a-z][a-z0-9+\-.]*://#i', $href)) {
                // jika ada scheme tapi tidak ada host dan ada fragment => ubah jadi fragment-only
                $host = parse_url($href, PHP_URL_HOST);
                $fragment = parse_url($href, PHP_URL_FRAGMENT);
                if ((empty($host) || $host === false) && !empty($fragment)) {
                    $a->setAttribute('href', '#' . $fragment);
                }
                // selain kasus di atas: biarkan (mis. https://example.com, https://example.com/page#frag)
                continue;
            }

            // relative paths atau query -> biarkan
            if (preg_match('#^(/|\.?/|\.\./|\?)#', $href)) {
                continue;
            }

            // jika tampak seperti domain tanpa scheme (mengandung titik, bukan email)
            // contoh: example.com or example.com/path
            if (preg_match('/^[^@\s]+?\.[^\/\s]+(?:\/.*)?$/', $href)) {
                // tambahkan https://
                $new = 'https://' . ltrim($href, '/');
                $a->setAttribute('href', $new);
                continue;
            }

            // Rel SEO dan keamanan dikontrol secara terpusat agar hasil Code/Rich Editor sama.
            $target = strtolower(trim($a->getAttribute('target')));
            $tokens = preg_split('/\s+/', strtolower(trim($a->getAttribute('rel'))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $rel = [];
            foreach (['nofollow', 'sponsored', 'ugc'] as $token) {
                if (in_array($token, $tokens, true)) $rel[] = $token;
            }
            if ($target === '_blank') $rel = array_merge($rel, ['noopener', 'noreferrer']);
            if ($rel) $a->setAttribute('rel', implode(' ', array_unique($rel)));
            else $a->removeAttribute('rel');
            if ($target !== '_blank') $a->removeAttribute('target');
        }

        $out = $doc->saveHTML();

        // bersihkan xml prolog yang kita tambahkan
        $out = function_exists('cms_strip_html_xml_preamble')
            ? cms_strip_html_xml_preamble((string)$out)
            : preg_replace('/\A(?:\s*<\\?xml\b[\s\S]*?\\?>)+\s*/i', '', (string)$out);
        // optional: hapus doctype jika ada
        $out = preg_replace('/^<!DOCTYPE.+?>/i', '', $out);

        return $out;
    }
}

if (!function_exists('content_editor_render_mount')) {
    /** Render a scoped editor shell; authorization and persistence remain caller-owned. */
    function content_editor_render_mount(array $options): string {
        $id = is_string($options['id'] ?? null) ? trim($options['id']) : '';
        $name = is_string($options['name'] ?? null) ? trim($options['name']) : 'content';
        $modes = array_key_exists('modes', $options) ? $options['modes'] : ['quill', 'codemirror'];
        if (!is_array($modes) || !array_is_list($modes) || !$modes || count($modes) > 2) {
            throw new InvalidArgumentException('Editor modes must be a non-empty list.');
        }
        foreach ($modes as $engine) {
            if (!in_array($engine, ['quill', 'codemirror'], true)) {
                throw new InvalidArgumentException('Unsupported editor mode.');
            }
        }
        if (count(array_unique($modes)) !== count($modes)) {
            throw new InvalidArgumentException('Duplicate editor mode.');
        }
        $mode = $options['initial_mode'] ?? $modes[0];
        $direction = is_string($options['direction'] ?? null) ? $options['direction'] : 'ltr';
        if (preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,63}\z/', $id) !== 1) {
            throw new InvalidArgumentException('Editor mount ID is invalid.');
        }
        $modeName = is_string($options['mode_name'] ?? null) ? trim($options['mode_name']) : $id . '_editor_mode';
        foreach ([$name, $modeName] as $fieldName) {
            if (preg_match('/\A[a-zA-Z_][a-zA-Z0-9_.-]{0,127}(?:\[\])?\z/', $fieldName) !== 1) {
                throw new InvalidArgumentException('Editor field name is invalid.');
            }
        }
        if (!in_array($mode, $modes, true)) {
            throw new InvalidArgumentException('Editor initial mode is invalid.');
        }
        if (!in_array($direction, ['ltr', 'rtl'], true)) {
            throw new InvalidArgumentException('Editor direction is invalid.');
        }
        $value = is_string($options['value'] ?? null) ? $options['value'] : '';
        $label = is_string($options['label'] ?? null) ? trim($options['label']) : '';
        $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $translate = static fn(string $value): string => function_exists('__') ? (string)__($value) : $value;
        $quillHidden = $mode === 'quill' ? '' : ' hidden';
        $codeHidden = $mode === 'codemirror' ? '' : ' hidden';
        $codeOnly = $modes === ['codemirror'];

        ob_start();
        ?>
        <div id="<?= $escape($id) ?>" class="jy-editor-mount" data-jyavani-editor-mount data-editor-engines="<?= implode(' ', $modes) ?>">
          <?php if ($label !== ''): ?><div id="<?= $escape($id) ?>-label" class="<?= $label === $translate('Content') ? 'sr-only' : 'field-label' ?>" data-editor-label><?= $escape($label) ?></div><?php endif; ?>
          <?php if (count($modes) === 2): ?>
          <p class="field-note jy-editor-complex-hint" data-editor-complex-hint hidden><?= $escape($translate('Complex HTML detected. CodeMirror preserves the source markup.')) ?></p>
          <?php else: ?>
          <input type="hidden" name="<?= $escape($modeName) ?>" value="<?= $mode ?>">
          <?php endif; ?>
          <div class="jy-editor-actions" data-editor-actions hidden></div>
          <?= content_editor_render_bar($id, array_intersect_key(['quill' => $translate('Quill'), 'codemirror' => $translate('CodeMirror')], array_flip($modes)), $mode, $modeName, false) ?>
          <?php if (!$codeOnly): ?>
          <textarea name="<?= $escape($name) ?>" data-editor-canonical hidden><?= $escape($value) ?></textarea>
          <?php endif; ?>
          <?php if (in_array('quill', $modes, true)): ?>
          <div id="<?= $escape($id) ?>-area-quill" class="adam-quill adam-quill--auto" data-editor-area="quill"<?= $quillHidden ?>>
            <div data-editor-toolbar></div>
            <div data-editor-quill dir="<?= $direction ?>"></div>
          </div>
          <?php endif; ?>
          <?php if (in_array('codemirror', $modes, true)): ?>
          <div id="<?= $escape($id) ?>-area-codemirror" class="<?= $codeOnly ? 'adam-cm-wrap' : 'jy-editor-code-wrap' ?>" data-editor-area="codemirror"<?= $codeHidden ?>>
            <textarea data-editor-codemirror dir="ltr"<?php if ($codeOnly): ?> name="<?= $escape($name) ?>" data-editor-canonical class="inpud" rows="20"<?php endif; ?>>
<?= $escape($value) ?></textarea>
          </div>
          <?php endif; ?>
        </div>
        <?php
        return (string)ob_get_clean();
    }
}

if (!function_exists('content_sidebar_override_normalize')) {
    function content_sidebar_override_normalize(mixed $value): string {
        $value = is_string($value) ? trim($value) : '';
        return in_array($value, ['left', 'right', 'hide'], true) ? $value : '';
    }
}

if (!function_exists('content_sidebar_overrides_enabled')) {
    function content_sidebar_overrides_enabled(PDO $pdo): bool {
        if (!function_exists('settings_get')) return true;
        return (string)(settings_get($pdo, 'sidebar_enabled', '1') ?? '1') !== '0';
    }
}
