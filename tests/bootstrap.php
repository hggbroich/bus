<?php

use App\Tests\Fixtures\EncryptionKeys;
use App\Tests\Fixtures\SamlKeys;
use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

if ($_SERVER['APP_DEBUG']) {
    umask(0000);
}

EncryptionKeys::create();
SamlKeys::create();
