<?php
if (!defined('PUBLIC_PATH')) exit;
global $pdo;
$view=$context['context']??'';
if (!in_array($view,['single.post','single.article','single.page'],true)) return;
// In Jyavani 2.4.1 the dashboard exposes single.article while the controller uses single.post.
$overrides=json_decode(settings_get($pdo,'sidebar_controller_overrides',''),true) ?: [];
$compat=$view==='single.post' && !isset($overrides[$view]) ? ($overrides['single.article']??[]) : [];
if (!empty($compat['hide'])) return;
if (function_exists('load_preset_widgets')) load_preset_widgets($pdo);
$widgets=trim(render_sidebar_widgets($pdo));
if ($widgets!=='') {
    $side=in_array($compat['position']??'',['left','right'],true)?$compat['position']:'default';
    echo '<div class="sc-widgets" data-side="'.$side.'">'.$widgets.'</div>';
}
