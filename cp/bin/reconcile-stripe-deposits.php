<?php

/*
 * Namingo Registry
 * Copyright (c) 2026 Namingo contributors
 * SPDX-License-Identifier: MIT
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}

require __DIR__ . '/../vendor/autoload.php';

try {
    $dotenv = Dotenv\Dotenv::createImmutable(__DIR__ . '/..');
    $dotenv->load();
    $dotenv->required('STRIPE_SECRET_KEY')->notEmpty();
    $dotenv->required('DB_DRIVER')->allowedValues(['mysql', 'pgsql']);
    $dotenv->required(['DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD']);
    $dsn = "{$_ENV['DB_DRIVER']}:host={$_ENV['DB_HOST']};port={$_ENV['DB_PORT']};dbname={$_ENV['DB_DATABASE']}";
    $db = new PDO($dsn, $_ENV['DB_USERNAME'], $_ENV['DB_PASSWORD']);
    $lookup = $db->prepare(
        "SELECT p.amount * 100 AS minor_amount, r.currency
         FROM payment_history p JOIN registrar r ON r.id = p.registrar_id
         WHERE p.gateway = 'stripe' AND p.gateway_reference IN (?, ?)"
    );

    // Use payment event times so delayed payments on older sessions are included.
    $stripe = new Stripe\StripeClient($_ENV['STRIPE_SECRET_KEY']);
    $events = $stripe->events->all([
        'types' => ['checkout.session.completed', 'checkout.session.async_payment_succeeded'],
        'created' => ['gte' => time() - 3 * 86400, 'lt' => time() - 600],
        'limit' => 100,
    ]);

    $review = false;
    $seen = [];
    foreach ($events->autoPagingIterator() as $event) {
        $session = $event->data->object;
        if ($session->payment_status !== 'paid' || empty($session->metadata->payment_context) || isset($seen[$session->id])) {
            continue;
        }
        $seen[$session->id] = true;
        $lookup->execute([$session->id, $session->payment_intent ?? null]);
        $rows = $lookup->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1 || (int)$rows[0]['minor_amount'] !== (int)$session->amount_total
            || $rows[0]['currency'] !== strtoupper($session->currency)) {
            $review = true;
            fwrite(STDERR, "Review Stripe event {$event->id}, session {$session->id}. Matching references: " . count($rows) . PHP_EOL);
        }
    }
    exit($review ? 2 : 0);
} catch (Throwable $e) {
    fwrite(STDERR, 'Stripe reconciliation failed (' . get_class($e) . '). Check Stripe access and database configuration.' . PHP_EOL);
    exit(1);
}
