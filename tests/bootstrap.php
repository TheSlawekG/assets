<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
$id=assets_uuid();
if(!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',$id) || assets_uuid_text(assets_uuid_bin($id))!==$id) throw new RuntimeException('UUID conversion failed.');
if(assets_string(['field'=>'  value  '],'field',10)!=='value') throw new RuntimeException('String normalisation failed.');
echo "Bootstrap tests passed.\n";
