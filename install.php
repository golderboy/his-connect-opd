<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') exit;
function stopSetup(string $reason):never {
    fwrite(STDERR,"Stopped: $reason".PHP_EOL);
    exit(1);
}
$root=dirname(__DIR__);
$web=$root.'/htdocs/his_connect_api';
$data=$root.'/his-connect-data';
if (!is_dir($root.'/htdocs') || !is_file($root.'/php/php.exe') || !is_dir($root.'/apache'))
    stopSetup('Place the package directly under XAMPP, outside htdocs.');
if(PHP_VERSION_ID<80200)stopSetup('PHP 8.2 or later required');
foreach(['pdo_mysql','pdo_sqlite','curl','mbstring','openssl','zlib'] as $ext)
    if(!extension_loaded($ext)) stopSetup("Enable $ext in php.ini");
if(file_exists($web)||file_exists($data))stopSetup('Existing app or data detected. Do not overwrite or reset history.');
require __DIR__.'/app/dispatch.php';
require __DIR__.'/app/his.php';
$files=['.htaccess','app.css','app.js','config-page.php','config.php','dispatch.php','his.php','index.php','moph.php','visit.sql'];
foreach($files as $f)if(!is_file(__DIR__.'/app/'.$f))stopSetup("Missing $f");
$template=__DIR__.'/config.his.inc.example';
$c=json_decode(file_get_contents($template),true,512,JSON_THROW_ON_ERROR);
foreach(FIELDS as $fields)foreach($fields as $key=>$label)
    if(!isset($c[$key]))stopSetup("Missing setting $key");
foreach([...PRIVATE_KEYS,'HOSPCODE','HIS_DB_HOST','HIS_DB_USER','HIS_DB_NAME'] as $key)
    if($c[$key]!=='')stopSetup('Use a clean package with blank credentials.');
if(!mkdir($data,0700))stopSetup('Cannot create private data folder');
if(!copy($template,$data.'/config.his.inc'))stopSetup('Cannot create settings');
new Dispatch($data.'/dispatch.sqlite',true);
if(!mkdir($web))stopSetup('Cannot create web folder');
foreach($files as $f){
    $src=__DIR__.'/app/'.$f;
    if(!copy($src,$web.'/'.$f)||hash_file('sha256',$src)!==hash_file('sha256',$web.'/'.$f))
        stopSetup("Copy failed: $f");
}
echo "HOSxP XE installed. Start Apache, then open http://localhost/his_connect_api/index.php?config".PHP_EOL;
