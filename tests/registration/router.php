<?php
// Local isolated HTTP test server; production .htaccess denies /tests.
if (PHP_SAPI !== 'cli-server') { http_response_code(403); exit; }
$root=dirname(__DIR__,2);
$path=rawurldecode(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH) ?: '/');
if (preg_match('~^/(?:\.git|includes|storage|tests|tools|vendor|photo/(?:includes|tools|storage))(?:/|$)|(?:^|/)_[^/]*\.php$~i',$path)) { http_response_code(403); exit('Accesso non consentito.'); }
if (preg_match('~^/squadra/(\d+)/?$~',$path,$m)) { $_GET['id']=$m[1]; require $root.'/squadra.php'; return; }
$file=$root.$path;
if (is_dir($file)) $file=rtrim($file,'/').'/index.php';
if (!is_file($file) && is_file($file.'.php')) $file.='.php';
$resolved=realpath($file);
if (!$resolved || !str_starts_with(strtolower($resolved),strtolower($root.DIRECTORY_SEPARATOR))) { http_response_code(404); exit('Pagina non trovata.'); }
if (strtolower(pathinfo($resolved,PATHINFO_EXTENSION))==='php') { require $resolved; return; }
return false;
