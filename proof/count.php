<?php

$p = new PDO('sqlite:' . $argv[1]);
$n = $rows = 0;
foreach ($p->query("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'ibexa%'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
    ++$n;
    $rows += (int)$p->query("SELECT COUNT(*) FROM \"$t\"")->fetchColumn();
}
$sql = $p->query("SELECT sql FROM sqlite_master WHERE tbl_name LIKE 'ibexa%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
echo "$n platform tables, $rows rows, schema ", md5(implode('', $sql));
