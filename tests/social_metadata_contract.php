<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/cfg/helpers/social_metadata.php';

function check_social(bool $ok, string $case): void
{
    if (!$ok) throw new RuntimeException($case);
    echo "PASS $case\n";
}

$widget = '[[widget:theme_section name="home.hero"]]';
$post = ['content' => $widget, 'meta' => '{"meta_tags":{"description":"Manual & custom"}}'];
check_social(social_description($post, 'Default', true) === 'Manual & custom', 'Manual description wins');
check_social(social_description($post, 'Default', false) === 'Default', 'Widgets use the site description');
$post['meta'] = ['meta_tags' => ['description' => '   ']];
$post['content'] = "<p>$widget</p><p>News &amp; <strong>updates</strong></p><div>Today</div>";
check_social(social_description($post, 'Default', true) === 'News & updates Today', 'Prefer readable copy');
check_social(social_excerpt('<!--hidden--><script>hidden</script><style>hidden</style><?php echo "private"; ?>') === '', 'No code');
check_social(social_excerpt('[private_file id="7"] [post_cat_shortcode cat="3"] [video src="file"]') === '', 'Core shortcodes');
check_social(social_excerpt('&#91;&#91;widget:example&#93;&#93;&nbsp;[News]') === '[News]', 'Encoded widget and literal brackets');
check_social(social_excerpt(str_repeat('界', 161)) === str_repeat('界', 157) . '...', 'UTF-8 limit');
check_social(social_description([], '', false) === '', 'Missing site description');
$origin = 'https://example.test';
check_social(social_image_url('/cover.jpg', $origin) === "$origin/cover.jpg", 'Site-relative image');
check_social(social_image_url('https://media.example.test/a.png', $origin) === 'https://media.example.test/a.png', 'Absolute image');
foreach (['file:///tmp/example', '//example.com', '/\\example.com', 'https://a:b@example.com', 'images/a.png', 'data:text/html,test'] as $bad) {
    check_social(social_image_url($bad, $origin) === '', 'Reject unsafe or ambiguous image');
}
foreach (['posts','pages','themes'] as $type) {
    foreach (['add','edit'] as $action) {
        $form = file_get_contents(dirname(__DIR__) . "/dashboard/admin/$type/$action.php");
        check_social(substr_count($form, 'content_editor_render_social_preview(') === 1, "$type $action preview");
    }
}
