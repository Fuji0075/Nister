<?php


// Database configuration for XAMPP/MySQL.
define('DB_HOST', '127.0.0.1');
define('DB_PORT', '3306');
define('DB_NAME', 'pos_inventory');
define('DB_USER', 'root');
define('DB_PASS', 'Glass_0075');

define('APP_NAME', 'Nister Digital Signate');
define('APP_TIMEZONE', 'Asia/Bangkok');

ini_set('default_charset', 'UTF-8');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}

date_default_timezone_set(APP_TIMEZONE);
