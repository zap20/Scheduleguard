<?php
require_once dirname(__DIR__) . '/config/database.php';
$pdo = db();
foreach (['schedule', 'classBlock', 'classBlockMember', 'enrollment', 'attendanceRecord', 'subject', 'room', 'curriculum'] as $t) {
    echo $t . ': ' . $pdo->query("SELECT COUNT(*) FROM `{$t}`")->fetchColumn() . PHP_EOL;
}
