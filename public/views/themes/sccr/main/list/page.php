<?php
if (!defined('PUBLIC_PATH')) exit;
$posts=$pages??[];
foreach ($posts as &$item) $item['type']='page';
unset($item);
$totalPages=$pages_total??1;
$page_title='Pages';
require __DIR__.'/post.php';
