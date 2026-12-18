<?php
declare(strict_types=1);
require dirname(__DIR__).'/cfg/helpers/hooks.php';
$pdo = new class extends PDO {public function __construct() {}};
$_SERVER['REQUEST_METHOD'] = 'GET';
foreach (['frontend_before_content', 'frontend_after_content'] as $hook) {
    add_action($hook, static function (array $entity, array $context, PDO $db) use ($hook, $pdo) {
        if ($db === $pdo) echo $hook.':'.$entity['type'].':'.$entity['id'].':'.$context['route'];
    });
}
foreach (['article'=>'single.post','page'=>'single.page','theme'=>'single.theme'] as $type=>$route) {
    $row = ['type'=>$type,'status'=>'published','id'=>23];
    $view = frontend_entity_viewed_notify($pdo,$row,'post',$type,$route,'/example/');
    foreach (['frontend_before_content','frontend_after_content'] as $hook) {
        if (frontend_content_output($hook,$view,$pdo)!=="$hook:$type:23:$route") throw new RuntimeException('Wrong output context');
        foreach ([['status'=>'private'],['status'=>'draft'],['is_deleted'=>1]] as $override) {
            $hidden = frontend_entity_viewed_notify($pdo,$override+$row,'post',$type,$route,null);
            if (frontend_content_output($hook,$hidden,$pdo)!=='') throw new RuntimeException('Non-public output');
        }
        $_GET['preview']='1';
        if (frontend_content_output($hook,$view,$pdo)!=='') throw new RuntimeException('Preview output');
        unset($_GET['preview']);
    }
}
add_action('frontend_after_content', static function () {echo 'partial';throw new RuntimeException();},1);
if (frontend_content_output('frontend_after_content',$view,$pdo)!=='frontend_after_content:theme:23:single.theme') throw new RuntimeException('Partial output escaped');
echo "PASS single content output and listener isolation\n";
