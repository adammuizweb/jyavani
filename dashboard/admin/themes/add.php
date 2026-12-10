<?php
declare(strict_types=1);

// /adiwira/admin/themes/add.php
require_once __DIR__ . '/../_deny.php';

if (!defined('DASHBOARD_CONTEXT') && !defined('ADAM_THEME')) {
    adiwira_admin_404();
}

require_once __DIR__ . '/../_guard.php';
require_once __DIR__ . '/../_notify.php';

[$user_id] = adiwira_require_permission($pdo, 'core.theme_content.create', false);
$user_role = authorization_active_legacy_role($pdo, $user_id);

if (function_exists('ensure_session_started')) {
    ensure_session_started(false);
} elseif (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

if (!function_exists('slugify')) {
    function slugify(string $text): string {
        $text = mb_strtolower($text, 'UTF-8');
        $text = preg_replace('/[^\p{L}\p{N}\-]+/u', '-', $text);
        $text = preg_replace('/[-]{2,}/', '-', $text);
        $text = trim((string)$text, '-');
        return $text ?: bin2hex(random_bytes(4));
    }
}

$base = ADMIN_BASE_PATH;
$return_to = function_exists('adiwira_safe_return_to')
    ? adiwira_safe_return_to((string)($_REQUEST['return_to'] ?? ''), $base . '/?page=admin/themes/index')
    : ($base . '/?page=admin/themes/index');

/* ---------- SAVE NONCE (anti double insert) ---------- */
$nonce_key = 'theme_add_nonce';
if (empty($_SESSION[$nonce_key])) {
    $_SESSION[$nonce_key] = bin2hex(random_bytes(12));
}
$save_nonce = (string)$_SESSION[$nonce_key];

$errors = [];

$title   = trim((string)($_POST['title'] ?? ''));
$slug    = trim((string)($_POST['slug'] ?? ''));
$publicPath = trim((string)($_POST['public_path'] ?? ''));
$content = (string)($_POST['content'] ?? '');
$requestedStatus = in_array((string)($_POST['status'] ?? ''), content_schedule_statuses(), true)
    ? (string)$_POST['status']
    : 'draft';
$scheduleAtIn = trim((string)($_POST['schedule_at'] ?? ''));
try {
    $schedule = content_schedule_resolve_for_site($pdo, $requestedStatus, $scheduleAtIn);
} catch (InvalidArgumentException $error) {
    $errors[] = __($error->getMessage());
    $schedule = ['status' => 'draft', 'publish_at_utc' => null];
}
$status = $schedule['status'];
$publishAtUtc = $schedule['publish_at_utc'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    if (!adiwira_csrf_validate((string)($_POST['csrf_token'] ?? ''))) {
        $errors[] = __('Invalid CSRF token.');
    }

    if (!hash_equals($save_nonce, (string)($_POST['save_nonce'] ?? ''))) {
        $errors[] = __('Token penyimpanan tidak valid. Muat ulang halaman.');
    }

    if ($title === '') {
        $errors[] = __('Title is required.');
    }

    if (trim($content) === '') {
        $errors[] = __('Content is required.');
    }

    $slug = $slug === '' ? slugify($title) : slugify($slug);

    if (empty($errors)) {
        $s = $pdo->prepare("SELECT id FROM posts WHERE slug = :slug LIMIT 1");
        $s->execute([':slug' => $slug]);
        if ($s->fetch()) {
            $errors[] = __('Slug already used.');
        }
    }

    if ($publicPath !== '' && empty($errors)) {
        try {
            $publicPath = content_route_normalize_path($publicPath);
            $conflict = content_route_path_conflict($pdo, $publicPath);
            if ($conflict !== null) $errors[] = __('Public path is already used or reserved.');
        } catch (Throwable $e) {
            $errors[] = __('Public path must contain lowercase letters, numbers, hyphens, underscores, and slashes only.');
        }
    }

    if (empty($errors)) {
        try {
            $metaDescription = trim((string)($_POST['meta_description'] ?? ''));
            $themeMeta = [];
            if ($metaDescription !== '') {
                $themeMeta['meta_tags']['description'] = $metaDescription;
            }
            $finalMeta = !empty($themeMeta) ? json_encode($themeMeta, JSON_UNESCAPED_UNICODE) : null;

            $authorId = ($user_role === 'admin' && !empty($_POST['created_by']))
                ? (int)$_POST['created_by']
                : $user_id;

            $postId = shortcode_collection_layout_content_mutation($pdo, static function () use ($pdo, $title, $slug, $content, $status, $publishAtUtc, $finalMeta, $authorId, $publicPath, $user_id): int {
                $pdo->beginTransaction();
                try {
                    if (!authorization_lock_actor_permissions($pdo, $user_id)
                        || !user_can($pdo, $user_id, 'core.theme_content.create')) {
                        throw new DomainException('Theme create permission changed.');
                    }
                    $authorLock = $pdo->prepare('SELECT id FROM users WHERE id = :id AND is_deleted = 0 AND is_locked = 0 FOR UPDATE');
                    $authorLock->execute([':id' => $authorId]);
                    if (!$authorLock->fetchColumn()) throw new DomainException('Theme owner target changed.');
                    $slugLock = $pdo->prepare("SELECT id FROM posts WHERE slug = :slug AND type IN ('article', 'page', 'theme') AND is_deleted = 0 LIMIT 1 FOR UPDATE");
                    $slugLock->execute([':slug' => $slug]);
                    if ($slugLock->fetchColumn()) throw new DomainException('Theme slug changed.');
                    $stmt = $pdo->prepare("
                        INSERT INTO posts
                            (title, slug, content, type, status, publish_at_utc, meta, created_by, updated_by, created_at, updated_at)
                        VALUES
                            (:title, :slug, :content, 'theme', :status, :publish_at_utc, :meta, :uid, :updated_by, NOW(), NOW())
                    ");
                    if (!$stmt->execute([
                        ':title'   => $title,
                        ':slug'    => $slug,
                        ':content' => $content,
                        ':status'  => $status,
                        ':publish_at_utc' => $publishAtUtc,
                        ':meta'    => $finalMeta,
                        ':uid'     => $authorId,
                        ':updated_by' => $user_id,
                    ])) {
                        throw new RuntimeException('Failed to save theme partial.');
                    }
                    $postId = (int)$pdo->lastInsertId();
                    if ($publicPath !== '') content_route_set_canonical($pdo, $postId, $publicPath);
                    $pdo->commit();
                    return $postId;
                } catch (Throwable $error) {
                    if ($pdo->inTransaction()) $pdo->rollBack();
                    throw $error;
                }
            });

            if ($postId > 0) {
                do_action('admin_theme_after_add', $postId, $pdo, array_replace($_POST, [
                    'status' => $status,
                    'editor_status' => $requestedStatus,
                    'publish_at_utc' => $publishAtUtc,
                ]));
                unset($_SESSION[$nonce_key]);
                adiwira_redirect_with_flash($return_to, 'success', __('Theme partial berhasil disimpan.'));
            }

            $errors[] = __('Failed to save to database.');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            error_log('themes/add.php error: ' . $e->getMessage());
            $errors[] = __('Terjadi kesalahan saat menyimpan data.');
        }
    }

    if (!empty($errors)) {
        $_SESSION[$nonce_key] = bin2hex(random_bytes(12));
        $save_nonce = (string)$_SESSION[$nonce_key];
    }
}
?>

<section class="adam-card">
  <h2 class="edit-heading"><?=_e('Add Theme / Partial')?></h2>

  <form method="post" id="theme-add-form" data-unsaved-guard>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="save_nonce" value="<?= htmlspecialchars($save_nonce, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="return_to" value="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>">

    <div class="form-toolbar theme-content-actions">
      <button type="submit" class="adam-button"><?= svg_ico('save', '', ['style' => 'width:16px;height:16px;vertical-align:middle;margin-right:4px']) ?> <?=_e('Save')?></button>
      <a href="<?= htmlspecialchars($return_to, ENT_QUOTES, 'UTF-8') ?>" class="adam-cancle"><?=_e('Cancel')?></a>
    </div>

    <div class="adam-accordion" id="theme-meta-accordion" data-open="1">
      <button
        type="button"
        class="adam-accordion-toggle"
        aria-expanded="true"
        aria-controls="theme-meta-body"
      >
        <?= svg_ico('cog', '', ['style' => 'width:16px;height:16px;vertical-align:middle;margin-right:4px']) ?> <?=_e('Theme Settings')?>
        <span class="chevron">▸</span>
      </button>

      <div class="adam-accordion-body" id="theme-meta-body">
        <label>
          <?=_e('Title')?> <span class="field-required" aria-hidden="true">*</span><span class="sr-only"> (<?=_e('Required')?>)</span><br>
          <input
            type="text"
            name="title"
            value="<?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?>"
            class="inpud"
            required
            aria-required="true"
          >
        </label>

        <div class="field-heading field-heading--spaced">
          <label for="theme-add-slug"><?=_e('Internal slug (optional)')?></label>
          <span class="field-help"><button type="button" class="field-help__trigger" aria-label="<?= htmlspecialchars(__('What is a slug?'), ENT_QUOTES, 'UTF-8') ?>" aria-describedby="theme-add-slug-help" aria-controls="theme-add-slug-help" aria-expanded="false">?</button><span id="theme-add-slug-help" class="field-help__tooltip" role="tooltip"><?= htmlspecialchars(__('An internal slug is a stable identifier for this theme partial. The public path below controls its web address.'), ENT_QUOTES, 'UTF-8') ?></span></span>
        </div>
        <input
          type="text"
          id="theme-add-slug"
          name="slug"
          value="<?= htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') ?>"
          class="inpud"
        >

        <div class="field-heading field-heading--spaced">
          <label for="theme-add-public-path"><?=_e('Public path (optional)')?></label>
          <span class="field-help"><button type="button" class="field-help__trigger" aria-label="<?= htmlspecialchars(__('What is a public path?'), ENT_QUOTES, 'UTF-8') ?>" aria-describedby="theme-add-public-path-help" aria-controls="theme-add-public-path-help" aria-expanded="false">?</button><span id="theme-add-public-path-help" class="field-help__tooltip" role="tooltip"><?= htmlspecialchars(__('A public path is the web address visitors use for this theme partial. Leave it empty for assignment-only partials.'), ENT_QUOTES, 'UTF-8') ?></span></span>
        </div>
        <label>
          <input type="text" id="theme-add-public-path" name="public_path" value="<?= htmlspecialchars($publicPath, ENT_QUOTES, 'UTF-8') ?>" class="inpud" placeholder="showcase/themes/example">
          <small class="adam-muted"><?=_e('Nested public URL. Leave empty for assignment-only partials.')?></small>
        </label>

        <label style="margin-top:.6rem;display:block">
          <?=_e('Meta Description')?><br>
          <textarea name="meta_description" rows="2" style="width:100%;padding:.4rem;border:1px solid var(--adam-border-2);border-radius:4px;background:var(--adam-card);color:var(--adam-text);font-size:13px;resize:vertical;box-sizing:border-box;margin-top:4px" maxlength="320" placeholder="<?=_e('Custom description for SEO & social share')?>"><?= htmlspecialchars((string)($_POST['meta_description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
        </label>

        <div class="content-publish-row" style="margin-top:.6rem">
          <label><?=_e('Status')?><br>
            <select name="status" class="inp">
              <option value="draft" <?= $requestedStatus === 'draft' ? 'selected' : '' ?>><?= _e('Draft') ?></option>
              <option value="published" <?= $requestedStatus === 'published' ? 'selected' : '' ?>><?= _e('Published') ?></option>
              <option value="private" <?= $requestedStatus === 'private' ? 'selected' : '' ?>><?= _e('Private') ?></option>
              <?php if (content_scheduling_enabled($pdo)): ?><option value="scheduled" <?= $requestedStatus === 'scheduled' ? 'selected' : '' ?>><?= _e('Scheduled') ?></option><?php endif; ?>
            </select>
          </label>
          <?php if (content_scheduling_enabled($pdo)): ?><label data-content-schedule hidden><?=_e('Publish At')?> (<?= htmlspecialchars(app_timezone_id(), ENT_QUOTES, 'UTF-8') ?>)<br>
            <input type="datetime-local" name="schedule_at" value="<?= htmlspecialchars($scheduleAtIn, ENT_QUOTES, 'UTF-8') ?>" class="inp">
            <span class="field-note"><?=_e('Required when status is Scheduled. The time must be in the future.')?></span>
          </label><?php endif; ?>
        </div>

        <?php if ($user_role === 'admin'): ?>
        <label style="margin-top:.6rem;display:block">
          <?=_e('Author')?><br>
          <select name="created_by" class="inpud">
            <?php
            $selected_author = (int)($_POST['created_by'] ?? $user_id);
            $authors = $pdo->query("SELECT id, email FROM users WHERE is_deleted = 0 ORDER BY email ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($authors as $a) {
                $sel = $a['id'] === $selected_author ? 'selected' : '';
                echo '<option value="' . $a['id'] . '" ' . $sel . '>' . htmlspecialchars($a['email'], ENT_QUOTES, 'UTF-8') . '</option>';
            }
            ?>
          </select>
        </label>
        <?php endif; ?>
      </div>
    </div>

    <div id="theme-add-content-label" class="field-label" data-required-editor-label><?=_e('Content (HTML / PHP fragment)')?> <span class="field-required" aria-hidden="true">*</span><span class="sr-only"> (<?=_e('Required')?>)</span></div>
    <div class="adam-cm-wrap">
      <textarea id="cm-textarea" style="width:100%;min-height:70vh;" aria-labelledby="theme-add-content-label" aria-required="true"><?= htmlspecialchars($content, ENT_QUOTES, 'UTF-8') ?></textarea>
    </div>
    <textarea id="content-textarea" name="content" style="display:none"><?= htmlspecialchars($content, ENT_QUOTES, 'UTF-8') ?></textarea>
  </form>
</section>

<?php
if (!empty($errors) && function_exists('adiwira_bootstrap_toasts_script')) {
    $items = array_map(static fn($msg) => ['type' => 'error', 'message' => (string)$msg], $errors);
    echo adiwira_bootstrap_toasts_script($items);
}
?>

<input type="hidden" id="editor-codemirror" checked>

<script>
  window.ADIWIRA = window.ADIWIRA || {};
  window.ADIWIRA_FORM_ID = 'theme-add-form';
</script>

<script src="/static/js/edit/codemirror.js?v=<?= (int)(@filemtime(PUBLIC_PATH . '/static/js/edit/codemirror.js') ?: 0) ?>"></script>
<script src="/static/js/edit/main-init.js"></script>
<script src="/static/dashboard/js/content-schedule.js"></script>

<script>
(function(){
  const form = document.getElementById('theme-add-form');
  const btn = form ? form.querySelector('button[type="submit"]') : null;
  let saving = false;

  function getCMValue(){
    if (window.ADIWIRA && window.ADIWIRA.cm && typeof window.ADIWIRA.cm.getValue === 'function') {
      return window.ADIWIRA.cm.getValue();
    }
    const cmHelper = window.ADIWIRA && window.ADIWIRA.codemirror;
    if (cmHelper && typeof cmHelper.getInstance === 'function') {
      const cm = cmHelper.getInstance();
      if (cm && typeof cm.getValue === 'function') return cm.getValue();
    }
    const ta = document.getElementById('cm-textarea');
    return ta ? ta.value : '';
  }

  if (form) {
    form.addEventListener('submit', function(e){
      if (saving) {
        e.preventDefault();
        return false;
      }

      saving = true;
      if (btn) btn.disabled = true;

      const canonical = document.getElementById('content-textarea');
      if (canonical) canonical.value = getCMValue();
    });
  }

  document.addEventListener('keydown', function(e){
    if ((e.ctrlKey || e.metaKey) && e.key === 's') {
      e.preventDefault();
      if (!saving && form) form.requestSubmit();
    }
  });
})();
</script>
