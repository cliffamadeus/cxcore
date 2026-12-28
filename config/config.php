<?php
session_start();

require_once(__DIR__ . '/../functions/activity.php');
require_once(__DIR__ . '/../functions/auth.php');
require_once(__DIR__ . '/../functions/redirect.php');
require_once(__DIR__ . '/../functions/session.php');
require_once(__DIR__ . '/../functions/csrf.php');
require_once(__DIR__ . '/../functions/secure-url.php');
require_once(__DIR__ . '/../functions/project-systems.php');


define('BASE_URL','http://localhost/cxcore');


//Require Composer Autoload
require_once(__DIR__ . '/../vendor/autoload.php');

//Load .env from the root directory (one level up from config/)
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/../');
$dotenv->load();

//Define constants using the .env variables, with fallbacks just in case
define('DB_HOST', $_ENV['DB_HOST'] ?? '');
define('DB_NAME', $_ENV['DB_NAME'] ??'');
define('DB_USER', $_ENV['DB_USER'] ?? '');
define('DB_PASS', $_ENV['DB_PASS'] ?? ''); // Note: DB_PASS constant, but DB_PASSWORD in .env

// Add Secure Salt
define('SECURE_URL_SALT', $_ENV['SECURE_URL_SALT'] ?? 'fallback_secret_key_change_me');

try{
    $pdo =new PDO(
        "mysql:host=" . DB_HOST . ";dbname=" .DB_NAME, DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
}catch(PDOException $e){
    die("Connection failed: " . $e->getMessage());
}
?>