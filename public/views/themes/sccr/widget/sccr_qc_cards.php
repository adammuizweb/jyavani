<?php
if (!defined('PUBLIC_PATH')) return;
require_once dirname(__DIR__).'/qc-helpers.php';
$groups=[
    'news'=>['recent-activity',3],
    'facility'=>['core-facilities',3],
    'paper'=>['original-articles',4]
];
if (!is_string($group??null) || !isset($groups[$group])) return;
foreach (sc_feed(...$groups[$group]) as $entry) sccr_qc_card($entry,$group);
