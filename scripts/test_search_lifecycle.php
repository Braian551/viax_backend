<?php
require_once __DIR__ . '/../services/SearchLifecycle.php';
$cases = [[0,false,0,'initial'],[300,false,0,'authorization_required'],
 [300,true,0,'extended'],[479,false,480,'extended'],[480,true,480,'authorization_required'],
 [480,false,600,'authorized'],[600,true,600,'expired']];
foreach ($cases as [$time,$activity,$consent,$expected]) {
 if (SearchLifecycle::decision($time,$activity,$consent) !== $expected) exit(1);
}
echo "Política verificada.\n";
