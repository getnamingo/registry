<?php

/*
 * Namingo Registry
 *
 * Copyright (c) 2023-2026 Association NAMINGO
 * Copyright (c) 2025-2026 Namingo contributors
 *
 * Originally developed by Taras Kondratyuk,
 * with contributions from Terbora Ltd.
 *
 * Licensed under the MIT License.
 * See the LICENSE file distributed with this software for the full license text.
 *
 * SPDX-License-Identifier: MIT
 */

use App\Security\PasswordHasher;

require __DIR__ . '/../vendor/autoload.php'; // Path to the Composer autoload file

// Load environment variables from .env file
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
$dotenv->load();

// Retrieve database connection details from environment variables
$dbDriver = $_ENV['DB_DRIVER'];
$dbHost = $_ENV['DB_HOST'];
$dbPort = $_ENV['DB_PORT'];
$dbName = $_ENV['DB_DATABASE'];
$dbUser = $_ENV['DB_USERNAME'];
$dbPass = $_ENV['DB_PASSWORD'];

// Retrieve admin details from environment variables
$email = getenv('PANEL_EMAIL');
$newPW = getenv('PANEL_PASSWORD');
$username = getenv('PANEL_USERNAME') ?: 'admin';

if ($newPW !== false) {
    $newPW = trim($newPW);
}

if ($email === false || $email === '') {
    die("PANEL_EMAIL is required." . PHP_EOL);
}

if ($newPW === false || $newPW === '') {
    die("PANEL_PASSWORD is required." . PHP_EOL);
}

if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    die("Invalid admin email address." . PHP_EOL);
}

$hashedPassword = PasswordHasher::hash($newPW);

try {
    // Create PDO instance
    if ($dbDriver == 'mysql') {
        $dsn = "mysql:host=$dbHost;port=$dbPort;dbname=$dbName;charset=utf8";
        $pdo = new PDO($dsn, $dbUser, $dbPass);
    } elseif ($dbDriver == 'pgsql') {
        $dsn = "pgsql:host=$dbHost;port=$dbPort;dbname=$dbName";
        $pdo = new PDO($dsn, $dbUser, $dbPass);
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    // SQL query
    $tfaEnabled = $dbDriver === 'pgsql' ? 'FALSE' : '0';
    $sql = "INSERT INTO users (email, password, username, status, verified, resettable, roles_mask, registered, last_login, force_logout, tfa_secret, tfa_enabled, auth_method, backup_codes) 
            VALUES (:email, :password, :username, 0, 1, 1, 0, 1, NULL, 0, NULL, $tfaEnabled, 'password', NULL)";

    // Prepare and execute SQL statement
    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':email' => $email,
        ':password' => $hashedPassword,
        ':username' => $username
    ]);

    echo "Admin user created successfully." . PHP_EOL;
} catch (PDOException $e) {
    // Handle error
    die("Error: " . $e->getMessage());
}