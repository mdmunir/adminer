<?php

use function Adminer\set_password;
use function Adminer\add_driver;

function adminer_object()
{
    require_once(__DIR__ . '/pg_remote_db.php');
    add_driver("pg_remote_db", "RemoteDb (REST API)");
    require_once(__DIR__ . '/pg_remote_db.php');
    class AdminerSoftware extends Adminer\Adminer
    {
        public function __construct()
        {
            $connection =  __DIR__ . '/config/connection.php';
            $connections = file_exists($connection) ? require($connection) : [];
            foreach ($connections as $config) {
                $vendor = $config['driver'] ?? 'server';
                if($vendor === 'mysql') {
                    $vendor = 'server';
                }
                $server = $config['server'] ?? 'localhost';
                $username = $config['username'] ?? 'root';
                $password = $config['password'] ?? '';
                $db = $config['db'] ?? '';
                set_password($vendor, $server, $username, $password);
                $_SESSION["db"][$vendor][$server][$username][$db] = true;
            }
        }
    }

    return new AdminerSoftware;
}

require(__DIR__ . '/CustomSessionHandler.php');
require(__DIR__ . '/libs/index.php');