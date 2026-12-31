<?php
// the tables of an SQLite file: platform tables, or is there "app_note"
$names = (new PDO('sqlite:' . $argv[1]))->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
echo count(preg_grep('/^(ez|ibexa_)/', $names)), ' platform tables, app_note ', in_array('app_note', $names, true) ? 'there' : 'missing', "\n";
