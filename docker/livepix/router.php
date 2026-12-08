<?php
// Serve only existing static files through PHP's local development server.
$path=parse_url($_SERVER['REQUEST_URI']??'/',PHP_URL_PATH);
$file=realpath(__DIR__.'/../../public'.rawurldecode($path?:'/'));
$root=realpath(__DIR__.'/../../public');
if($file&&str_starts_with($file,$root.DIRECTORY_SEPARATOR)&&is_file($file))return false;
require __DIR__.'/../../public/index.php';
