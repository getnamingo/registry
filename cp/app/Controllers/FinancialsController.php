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

namespace App\Controllers;

use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use Mpociot\VatCalculator\VatCalculator;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use Ramsey\Uuid\Uuid;
use League\ISO3166\ISO3166;

class FinancialsController extends Controller
{
    private const PAYMENT_GATEWAYS = [
        'stripe' => [
            'create' => 'createStripePayment',
            'verify' => 'verifyStripePayment',
        ],
        'liqpay' => [
            'create' => 'createLiqPayPayment',
            'verify' => 'verifyLiqPayPayment',
        ],
        'revolut' => [
            'create' => 'createRevolutPayment',
            'verify' => 'verifyRevolutPayment',
        ],
        'revolutpay' => [
            'create' => 'createRevolutPayPayment',
            'verify' => 'verifyRevolutPayPayment',
        ],
        'plata' => [
            'create' => 'createPlataPayment',
            'verify' => 'verifyPlataPayment',
        ],
        'adyen' => [
            'create' => 'createAdyenPayment',
            'verify' => 'verifyAdyenPayment',
        ],
        'now' => [
            'create' => 'createNowPayment',
            'verify' => 'verifyNowPayment',
        ],
        'nicky' => [
            'create' => 'createNickyPayment',
            'verify' => 'verifyNickyPayment',
        ],
    ];

    public function transactions(Request $request, Response $response)
    {
        return view($response,'admin/financials/transactions.twig');
    }

    public function overview(Request $request, Response $response)
    {
        return view($response,'admin/financials/overview.twig');
    }

    public function invoices(Request $request, Response $response)
    {
        $db = $this->container->get('db');
        return view($response,'admin/financials/invoices.twig', [
            'legacyInvoiceMaxId' => (int) $db->selectValue("SELECT value FROM settings WHERE name = 'legacy_invoice_max_id'"),
        ]);
    }

    public function markInvoicePaid(Request $request, Response $response, $id): Response
    {
        if (!currentUserHasAnyRole([0])) {
            return $response->withStatus(403);
        }

        $db = $this->container->get('db');
        $flash = $this->container->get('flash');
        $legacyMaxId = (int) $db->selectValue("SELECT value FROM settings WHERE name = 'legacy_invoice_max_id'");
        $db->beginTransaction();
        try {
            $invoice = $db->selectRow(
                "SELECT i.invoice_number, r.accountBalance AS balance
                 FROM invoices i JOIN registrar r ON r.id = i.registrar_id
                 WHERE i.id = ? AND i.id > ? AND i.payment_status IN ('unpaid', 'overdue')
                 FOR UPDATE",
                [$id, $legacyMaxId]
            );
            if (!$invoice || $invoice['balance'] < 0) {
                $db->rollBack();
                $flash->addMessage('error', $invoice
                    ? 'The registrar still has a negative balance.'
                    : 'This invoice cannot be marked as paid.');
                return $response->withHeader('Location', '/invoices')->withStatus(303);
            }

            // Charges were debited as they occurred. Settlement only confirms payment.
            $db->exec("UPDATE invoices SET payment_status = 'paid', updated_at = CURRENT_TIMESTAMP WHERE id = ?", [$id]);
            $db->insert('users_audit', [
                'user_id' => $_SESSION['auth_user_id'],
                'user_event' => 'invoice.mark_paid',
                'user_resource' => 'control.panel',
                'user_agent' => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
                'user_ip' => substr(get_client_ip(), 0, 45),
                'event_time' => date('Y-m-d H:i:s'),
                'user_data' => json_encode(['invoice_id' => (int) $id, 'invoice_number' => $invoice['invoice_number']]),
            ]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }
            throw $e;
        }

        $flash->addMessage('success', 'Invoice marked as paid.');
        return $response->withHeader('Location', '/invoice/' . $invoice['invoice_number'])->withStatus(303);
    }

    public function viewInvoice(Request $request, Response $response, $args)
    {
        $invoiceNumberPattern = '/^[A-Za-z]+\d+-?\d+$/';
        $args = trim($args);

        if (preg_match($invoiceNumberPattern, $args)) {
            $invoiceNumber = $args; // valid format
        } else {
            $this->container->get('flash')->addMessage('error', 'Invalid invoice number');
            return $response->withHeader('Location', '/invoices')->withStatus(302);
        }

        $iso3166 = new ISO3166();
        $db = $this->container->get('db');
        // Get the current URI
        $uri = $request->getUri()->getPath();
        $invoice_details = $db->selectRow('SELECT * FROM invoices WHERE invoice_number = ?',
        [ $invoiceNumber ]
        );

        if ($invoice_details && (int) ($_SESSION['auth_roles'] ?? -1) !== 0) {
            $allowed = $db->selectValue('SELECT 1 FROM registrar_users WHERE user_id = ? AND registrar_id = ?',
                [ $_SESSION['auth_user_id'], $invoice_details['registrar_id'] ]);
            if (!$allowed) {
                $invoice_details = null;
            }
        }

        if (!$invoice_details) {
            $this->container->get('flash')->addMessage('error', 'Invoice not found');
            return $response->withHeader('Location', '/invoices')->withStatus(302);
        }

        $legacyMaxId = (int) $db->selectValue("SELECT value FROM settings WHERE name = 'legacy_invoice_max_id'");
        if ($invoice_details['payment_status'] === 'unpaid' && $invoice_details['id'] <= $legacyMaxId) {
            $invoice_details['payment_status'] = 'issued';
        }

        $billing = $db->selectRow('SELECT * FROM registrar_contact WHERE id = ?',
        [ $invoice_details['billing_contact_id'] ]
        );
        $companyNumberColumn = envi('DB_DRIVER') === 'pgsql' ? '"companyNumber"' : 'companyNumber';
        $vatNumberColumn = envi('DB_DRIVER') === 'pgsql' ? '"vatNumber"' : 'vatNumber';
        $billing_company = $db->selectValue("SELECT $companyNumberColumn FROM registrar WHERE id = ?",
        [ $invoice_details['registrar_id'] ]
        );
        $account = $db->selectRow('SELECT currency, accountBalance AS balance FROM registrar WHERE id = ?',
            [$invoice_details['registrar_id']]
        );
        $currency = $account['currency'];
        $billing_vat = $db->selectValue("SELECT $vatNumberColumn FROM registrar WHERE id = ?",
        [ $invoice_details['registrar_id'] ]
        );
        $company_name = $db->selectValue("SELECT value FROM settings WHERE name = 'company_name'");
        $company_number = $db->selectValue("SELECT value FROM settings WHERE name = 'company_number'");
        $address = $db->selectValue("SELECT value FROM settings WHERE name = 'address'");
        $address2 = $db->selectValue("SELECT value FROM settings WHERE name = 'address2'");
        $cc = $db->selectValue("SELECT value FROM settings WHERE name = 'cc'");
        $vat_number = $db->selectValue("SELECT value FROM settings WHERE name = 'vat_number'");
        $phone = $db->selectValue("SELECT value FROM settings WHERE name = 'phone'");
        $email = $db->selectValue("SELECT value FROM settings WHERE name = 'email'");

        $issueDate = new \DateTime($invoice_details['issue_date']);
        $firstDayPrevMonth = (clone $issueDate)->modify('first day of last month')->format('Y-m-d');
        $firstDayThisMonth = $issueDate->format('Y-m-01');
        $statement = $db->select(
            "SELECT * FROM statement WHERE registrar_id = ? AND date >= ? AND date < ? AND domain_name <> 'deposit'",
            [$invoice_details['registrar_id'], $firstDayPrevMonth, $firstDayThisMonth]
        );
        
        $refunds = $db->select("
            SELECT 
                date,
                description,
                amount * -1 AS amount -- negate the refund to show as negative
            FROM payment_history
            WHERE registrar_id = ?
              AND date >= ? AND date < ?
              AND description LIKE '%provides a credit%'
        ", [
            $invoice_details['registrar_id'],
            $firstDayPrevMonth,
            $firstDayThisMonth
        ]) ?? [];

        foreach ($refunds as &$r) {
            $r['domain_name'] = '(refund)';
            $r['command'] = 'REFUND';
            $r['type'] = 'credit';

            if (preg_match('/domain ([a-z0-9.-]+\.[a-z]{2,})/i', $r['description'], $matchDomain)) {
                $r['domain_name'] = $matchDomain[1];
            }

            if (preg_match('/provides a credit (.*)$/i', $r['description'], $matchReason)) {
                $r['reason'] = trim($matchReason[1]);
            } else {
                $r['reason'] = $r['description']; // fallback
            }
        }
        unset($r);

        $allTransactions = array_merge((array) $statement, (array) $refunds);
        usort($allTransactions, fn($a, $b) => strtotime($a['date']) <=> strtotime($b['date']));

        $vat_number = invoiceVatNumber((string) $vat_number, (string) $cc);
        $netPrice = $grossPrice = $invoice_details['total_amount'];
        $taxRate = $taxValue = 0;
        if ($vat_number !== null) {
            $billing_vat = invoiceVatNumber((string) $billing_vat, $billing['cc']);
            $ukRegistry = str_starts_with($vat_number, 'GB');
            $vatCalculator = new VatCalculator($ukRegistry ? ['rules' => ['GB' => 0.20]] : []);
            $vatCalculator->setBusinessCountryCode($ukRegistry ? 'GB' : strtoupper($cc));
            // UK registrar services use the domestic rate only for UK business customers.
            $grossPrice = $vatCalculator->calculate($netPrice, strtoupper($billing['cc']), company: $ukRegistry);
            $taxRate = $vatCalculator->getTaxRate();
            $taxValue = $vatCalculator->getTaxValue();
        }
        $billing_country = $iso3166->alpha2($billing['cc']);
        $billing_country = $billing_country['name'];

        $locale = $_SESSION['_lang'] ?? 'en_US'; // Fallback to 'en_US' if no locale is set

        // Initialize the number formatter for the locale
        $numberFormatter = new \NumberFormatter($locale, \NumberFormatter::DECIMAL);
        $currencyFormatter = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);

        // Format values explicitly with the session currency
        $formattedVatRate = $numberFormatter->format($taxRate * 100) . "%";
        $formattedVatAmount = $currencyFormatter->formatCurrency($taxValue, $currency);
        $formattedNetPrice = $currencyFormatter->formatCurrency($netPrice, $currency);
        $formattedTotalAmount = $currencyFormatter->formatCurrency($grossPrice, $currency);

        // Pass formatted values to Twig
        return view($response, 'admin/financials/viewInvoice.twig', [
            'invoice_details' => $invoice_details,
            'showSettlement' => currentUserHasAnyRole([0]) && $invoice_details['id'] > $legacyMaxId
                && in_array($invoice_details['payment_status'], ['unpaid', 'overdue'], true),
            'balanceCovered' => $account['balance'] >= 0,
            'billing' => $billing,
            'billing_company' => $billing_company,
            'billing_vat' => $billing_vat,
            'statement' => $allTransactions,
            'company_name' => $company_name,
            'company_number' => $company_number,
            'address' => $address,
            'address2' => $address2,
            'cc' => $cc,
            'vat_number' => $vat_number,
            'phone' => $phone,
            'email' => $email,
            'vatRate' => $formattedVatRate,
            'vatAmount' => $formattedVatAmount,
            'netPrice' => $formattedNetPrice,
            'total' => $formattedTotalAmount,
            'currentUri' => $uri,
            'billing_country' => $billing_country,
        ]);

    }
    
    public function deposit(Request $request, Response $response)
    {
        if (!currentUserHasAnyRole([0, 4, 8, 64])) {
            return $response->withHeader('Location', '/overview')->withStatus(302);
        }

        if ($_SESSION["auth_roles"] != 0) {
            $db = $this->container->get('db');
            $balance = $db->selectRow('SELECT name, accountBalance AS "accountBalance", creditLimit AS "creditLimit" FROM registrar WHERE id = ?',
            [ $_SESSION["auth_registrar_id"] ]
            );
            $currency = $_SESSION['_currency'];
            $enabledGateways = array_values(array_filter(
                array_keys(self::PAYMENT_GATEWAYS),
                fn(string $gateway) => $this->paymentGatewayEnabled($gateway)
                    && ($gateway !== 'stripe' || trim((string)envi('STRIPE_WEBHOOK_SECRET')) !== '')
            ));

            return view($response,'admin/financials/deposit-registrar.twig', [
                'balance_user' => $balance,
                'currency' => $currency,
                'enabledGateways' => $enabledGateways,
            ]);
        }

        if ($request->getMethod() === 'POST') {
            // Retrieve POST data
            $data = $request->getParsedBody();
            $db = $this->container->get('db');
            $registrar_id = $data['registrar'];
            $amount = $data['amount'];
            $description = "funds added to account balance";
            if (!empty($data['description'])) {
                $description .= " (" . $data['description'] . ")";
            }

            $isPositiveNumberWithTwoDecimals = filter_var($amount, FILTER_VALIDATE_FLOAT) !== false
                && preg_match('/^\d+(\.\d{1,2})?$/', $amount)
                && (float)$amount > 0;

            if ($isPositiveNumberWithTwoDecimals) {
                $db->beginTransaction();

                try {
                    if (!creditRegistrarBalance($db, (int)$registrar_id, $amount)) {
                        throw new \RuntimeException('Registrar account does not exist');
                    }

                    $currentDateTime = new \DateTime();
                    $date = $currentDateTime->format('Y-m-d H:i:s.v');
                    $db->insert(
                        'statement',
                        [
                            'registrar_id' => $registrar_id,
                            'date' => $date,
                            'command' => 'create',
                            'domain_name' => 'deposit',
                            'length_in_months' => 0,
                            'fromS' => $date,
                            'toS' => $date,
                            'amount' => $amount
                        ]
                    );

                    $db->insert(
                        'payment_history',
                        [
                            'registrar_id' => $registrar_id,
                            'date' => $date,
                            'description' => $description,
                            'amount' => $amount
                        ]
                    );
                    
                    $db->commit();
                } catch (\Throwable $e) {
                    if ($db->isTransactionActive()) {
                        $db->rollBack();
                    }
                    $this->container->get('flash')->addMessage('error', 'Database failure: '.$e->getMessage());
                    return $response->withHeader('Location', '/deposit')->withStatus(302);
                }
                
                $this->container->get('flash')->addMessage('success', 'Deposit successfully added. The registrar\'s account balance has been updated.');
                return $response->withHeader('Location', '/deposit')->withStatus(302);
            } else {
                $this->container->get('flash')->addMessage('error', 'Invalid entry: Deposit amount must be positive. Please enter a valid amount.');
                return $response->withHeader('Location', '/deposit')->withStatus(302);
            }
        }
            
        $db = $this->container->get('db');
        $registrars = $db->select("SELECT id, clid, name FROM registrar");

        return view($response,'admin/financials/deposit.twig', [
            'registrars' => $registrars
        ]);
    }

    public function createPayment(Request $request,    Response $response,    string $gateway): Response {
        $gateway = strtolower(trim($gateway));
        $definition = self::PAYMENT_GATEWAYS[$gateway] ?? null;

        if (!$definition || !$definition['create']) {
            $response->getBody()->write(json_encode([
                'error' => 'Unknown payment gateway.',
            ]));

            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }

        if (!$this->paymentGatewayEnabled($gateway)) {
            $response->getBody()->write(json_encode([
                'error' => 'This payment gateway is not enabled.',
            ]));

            return $response->withHeader('Content-Type', 'application/json')->withStatus(403);
        }

        $handler = $definition['create'];

        return $this->{$handler}($request, $response);
    }

    public function paymentReturn(Request $request,    Response $response,    string $gateway): Response {
        $gateway = strtolower(trim($gateway));
        $definition = self::PAYMENT_GATEWAYS[$gateway] ?? null;
        $flash = $this->container->get('flash');
        $redirectUrl = '/deposit';
        $stage = 'verification';

        if (!$definition || !$definition['verify'] || !$this->paymentGatewayEnabled($gateway)) {
            $flash->addMessage('error', 'Unknown payment gateway.');

            return $response->withHeader('Location', '/deposit')->withStatus(302);
        }

        try {
            $handler = $definition['verify'];

            /*
             * The provider method verifies the returned data with the provider
             * and returns the normalized payment array documented below.
             */
            $payment = $this->{$handler}($request, 'return');

            if (!is_array($payment) || empty($payment['status'])) {
                throw new \RuntimeException(
                    'The payment gateway returned an invalid result.'
                );
            }

            // Never trust a gateway name returned by request/provider data.
            $payment['gateway'] = $gateway;

            $invoiceId = isset($payment['invoice_id'])
                ? (int) $payment['invoice_id']
                : null;

            $redirectUrl = $payment['redirect_url']
                ?? ($invoiceId ? "/invoice/{$invoiceId}" : '/deposit');

            // Prevent a provider result from becoming an open redirect.
            if (!is_string($redirectUrl) || !str_starts_with($redirectUrl, '/')) {
                $redirectUrl = '/deposit';
            }

            switch ($payment['status']) {
                case 'paid':
                    /*
                     * This must be idempotent because both the browser return
                     * and provider webhook may report the same payment.
                     */
                    $stage = 'settlement';
                    $this->processPaidPayment($payment);

                    $message = ($payment['type'] ?? null) === 'invoice'
                        ? 'Invoice payment received successfully.'
                        : 'Deposit received successfully.';

                    $flash->addMessage('success', $message);
                    break;

                case 'pending':
                    $flash->addMessage('warning', 'Your payment is still processing.');
                    break;

                case 'failed':
                case 'cancelled':
                    $flash->addMessage('error',    'The payment was not completed.');
                    break;

                default:
                    $flash->addMessage('warning', 'The payment status could not be determined.');
                    break;
            }

            return $response->withHeader('Location', $redirectUrl)->withStatus(302);
        } catch (\Throwable $e) {
            $db = $this->container->get('db');
            $db->insert('error_log', [
                'channel' => 'payment',
                'level' => 400,
                'level_name' => 'ERROR',
                'message' => "Payment return {$stage} failed for {$gateway}",
                'context' => json_encode([
                    'stage' => $stage,
                    'gateway' => $gateway,
                    'exception' => [
                        'class' => get_class($e),
                        'message' => $e->getMessage(),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                    ],
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'extra' => json_encode([], JSON_FORCE_OBJECT),
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            $flash->addMessage('error',    'We could not verify your payment. Please contact support if the payment was charged.');

            return $response->withHeader('Location', $redirectUrl)->withStatus(302);
        }
    }

    public function paymentWebhook(Request $request, Response $response, string $gateway): Response {
        $gateway = strtolower(trim($gateway));
        $definition = self::PAYMENT_GATEWAYS[$gateway] ?? null;

        if (!$definition || !$definition['verify'] || !$this->paymentGatewayEnabled($gateway)) {
            $response->getBody()->write(json_encode([
                'error' => 'Unknown payment gateway.',
            ]));

            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }

        try {
            $handler = $definition['verify'];

            /*
             * The verifier must validate the provider signature/HMAC before
             * returning any payment data.
             */
            $payment = $this->{$handler}($request, 'webhook');

            /*
             * Null means a valid but irrelevant event, such as a notification
             * unrelated to a successful payment.
             */
            if ($payment === null) {
                $response->getBody()->write(json_encode([
                    'received' => true,
                    'ignored' => true,
                ]));

                return $response->withHeader('Content-Type', 'application/json')->withStatus(200);
            }

            if (!is_array($payment) || empty($payment['status'])) {
                throw new \RuntimeException(
                    'The payment gateway returned an invalid webhook result.'
                );
            }

            $payment['gateway'] = $gateway;

            if ($payment['status'] === 'paid') {
                // Safe even if called earlier by paymentReturn().
                $this->processPaidPayment($payment);
            }

            $response->getBody()->write(json_encode([
                'received' => true,
            ]));

            return $response->withHeader('Content-Type', 'application/json')->withStatus(200);
        } catch (\InvalidArgumentException $e) {
            // Used by provider verifiers for an invalid signature or payload.
            $response->getBody()->write(json_encode([
                'error' => 'Invalid webhook.',
            ]));

            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        } catch (\Throwable $e) {
            $db = $this->container->get('db');
            $db->insert('error_log', [
                'channel' => 'payment',
                'level' => 400,
                'level_name' => 'ERROR',
                'message' => "Payment webhook processing failed for {$gateway}",
                'context' => json_encode([
                    'gateway' => $gateway,
                    'exception' => [
                        'class' => get_class($e),
                        'message' => $e->getMessage(),
                        'file' => $e->getFile(),
                        'line' => $e->getLine(),
                    ],
                ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'extra' => json_encode([], JSON_FORCE_OBJECT),
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            // Non-2xx response tells the gateway to retry the webhook.
            $response->getBody()->write(json_encode([
                'error' => 'Webhook processing failed.',
            ]));

            return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
        }
    }

    private function createStripePayment(Request $request, Response $response): Response
    {
        if (trim((string)envi('STRIPE_WEBHOOK_SECRET')) === '') {
            return $this->jsonResponse($response, ['error' => 'Stripe deposits are unavailable. Contact the registry.'], 503);
        }

        $context = $this->paymentContextFromRequest($request, 'stripe');
        $email = trim($context['email']);
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->jsonResponse($response, ['error' => 'A valid account email is required for Stripe receipts.'], 422);
        }

        $stripe = new \Stripe\StripeClient((string)envi('STRIPE_SECRET_KEY'));

        $session = $stripe->checkout->sessions->create([
            'line_items' => [[
                'price_data' => [
                    'currency' => strtolower($context['currency']),
                    'product_data' => ['name' => $context['description']],
                    'unit_amount' => $context['amount_minor'],
                ],
                'quantity' => 1,
            ]],
            'mode' => 'payment',
            'customer_email' => $email,
            'success_url' => $this->appUrl(
                '/payment/stripe/return?session_id={CHECKOUT_SESSION_ID}'
            ),
            'cancel_url' => $this->cancelUrl($context),
            'metadata' => ['payment_context' => $context['token']],
            'payment_intent_data' => [
                'receipt_email' => $email,
                'metadata' => ['payment_context' => $context['token']],
            ],
        ]);

        if (empty($session->url)) {
            throw new \RuntimeException('Stripe did not return a checkout URL.');
        }

        $this->clearPendingInvoice($context);

        return $this->jsonResponse($response, ['url' => (string)$session->url]);
    }

    private function verifyStripePayment(Request $request, string $channel): ?array
    {
        if ($channel === 'webhook') {
            $secret = trim((string)envi('STRIPE_WEBHOOK_SECRET'));
            $signature = $request->getHeaderLine('Stripe-Signature');
            if ($secret === '' || $signature === '') {
                throw new \InvalidArgumentException('Stripe webhook signing is not configured.');
            }

            try {
                $event = \Stripe\Webhook::constructEvent(
                    (string)$request->getBody(),
                    $signature,
                    $secret
                );
            } catch (\UnexpectedValueException | \Stripe\Exception\SignatureVerificationException $exception) {
                throw new \InvalidArgumentException('Invalid Stripe signature.', 0, $exception);
            }

            if (!in_array($event->type, [
                'checkout.session.completed',
                'checkout.session.async_payment_succeeded',
                'checkout.session.async_payment_failed',
                'checkout.session.expired',
            ], true)) {
                return null;
            }

            $session = $event->data->object;
            if (!isset($session->metadata->payment_context)) {
                return null; // Other Checkout flows, including registrar onboarding.
            }

            $status = match ($event->type) {
                'checkout.session.async_payment_failed' => 'failed',
                'checkout.session.expired' => 'cancelled',
                default => in_array(
                    (string)($session->payment_status ?? ''),
                    ['paid', 'no_payment_required'],
                    true
                ) ? 'paid' : 'pending',
            };
        } else {
            $sessionId = trim((string)($request->getQueryParams()['session_id'] ?? ''));
            if ($sessionId === '') {
                throw new \InvalidArgumentException('Missing Stripe session ID.');
            }

            $stripe = new \Stripe\StripeClient((string)envi('STRIPE_SECRET_KEY'));
            $session = $stripe->checkout->sessions->retrieve($sessionId, []);
            $status = in_array(
                (string)($session->payment_status ?? ''),
                ['paid', 'no_payment_required'],
                true
            ) ? 'paid' : 'pending';
        }

        $token = trim((string)($session->metadata->payment_context ?? ''));
        $reference = trim((string)($session->id ?? ''));
        // Deposits settled before the switch to Checkout Session IDs used the PaymentIntent ID.
        if ($status === 'paid' && !empty($session->payment_intent) && $this->container->get('db')->selectValue(
            "SELECT 1 FROM payment_history WHERE gateway = 'stripe' AND gateway_reference = ?",
            [(string)$session->payment_intent]
        )) {
            $reference = (string)$session->payment_intent;
        }
        $amountMinor = $session->amount_total ?? null;
        $currency = strtoupper((string)($session->currency ?? ''));

        if ($status !== 'paid' && ($amountMinor === null || $currency === '')) {
            return $this->pendingPayment('stripe', $token, $reference, $status);
        }

        return $this->verifiedPayment(
            'stripe',
            $reference,
            $status,
            $this->amountFromMinor($amountMinor),
            $currency,
            $token
        );
    }

    private function createLiqPayPayment(Request $request, Response $response): Response
    {
        $context = $this->paymentContextFromRequest($request, 'liqpay');
        $liqpay = new LiqPay(
            (string)envi('LIQPAY_PUBLIC_KEY'),
            (string)envi('LIQPAY_PRIVATE_KEY')
        );
        $language = strtolower(substr((string)($_SESSION['_lang'] ?? 'en'), 0, 2));

        $raw = $liqpay->cnb_form_raw([
            'version' => 3,
            'action' => 'pay',
            'amount' => (float)$context['amount'],
            'currency' => $context['currency'],
            'description' => $context['description'],
            'language' => in_array($language, ['uk', 'en'], true) ? $language : 'en',
            'order_id' => $context['token'],
            'result_url' => $this->appUrl(
                '/payment/liqpay/return?order_id=' . rawurlencode($context['token'])
            ),
            'server_url' => $this->appUrl('/payment/liqpay/webhook'),
        ]);

        if (!is_array($raw) || empty($raw['url']) || empty($raw['data']) || empty($raw['signature'])) {
            throw new \RuntimeException('LiqPay did not return checkout data.');
        }

        $this->clearPendingInvoice($context);

        return $this->view->render(
            $response,
            'admin/financials/liqpay_post_bridge.twig',
            ['raw' => $raw]
        );
    }

    private function verifyLiqPayPayment(Request $request, string $channel): array
    {
        if ($channel === 'webhook') {
            $body = $request->getParsedBody();
            if (!is_array($body)) {
                parse_str((string)$request->getBody(), $body);
            }

            $encoded = trim((string)($body['data'] ?? ''));
            $signature = trim((string)($body['signature'] ?? ''));
            $privateKey = (string)envi('LIQPAY_PRIVATE_KEY');
            $expected = base64_encode(sha1($privateKey . $encoded . $privateKey, true));

            if ($encoded === '' || $signature === '' || !hash_equals($expected, $signature)) {
                throw new \InvalidArgumentException('Invalid LiqPay signature.');
            }

            $decoded = base64_decode($encoded, true);
            $data = $decoded === false ? null : json_decode($decoded, true);
            if (!is_array($data)) {
                throw new \InvalidArgumentException('Invalid LiqPay payload.');
            }
        } else {
            $orderId = trim((string)($request->getQueryParams()['order_id'] ?? ''));
            if ($orderId === '') {
                throw new \InvalidArgumentException('Missing LiqPay order ID.');
            }

            $liqpay = new LiqPay(
                (string)envi('LIQPAY_PUBLIC_KEY'),
                (string)envi('LIQPAY_PRIVATE_KEY')
            );
            $result = $liqpay->api('payment/status', [
                'version' => 3,
                'action' => 'status',
                'order_id' => $orderId,
            ]);
            $data = json_decode(json_encode($result, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
        }

        $providerStatus = strtolower((string)($data['status'] ?? ''));
        $status = match ($providerStatus) {
            'success', 'sandbox' => 'paid',
            'failure', 'error' => 'failed',
            'reversed', 'unsubscribed' => 'cancelled',
            default => 'pending',
        };
        $token = trim((string)($data['order_id'] ?? ''));
        $reference = trim((string)(
            $data['payment_id']
            ?? $data['transaction_id']
            ?? $data['liqpay_order_id']
            ?? $token
        ));

        return $this->verifiedPayment(
            'liqpay',
            $reference,
            $status,
            $data['amount'] ?? '',
            (string)($data['currency'] ?? ''),
            $token
        );
    }

    /**
     * Revolut card pop-up adapter.
     */
    private function createRevolutPayment(Request $request, Response $response): Response
    {
        return $this->createRevolutOrder($request, $response, 'revolut', 'card');
    }

    private function verifyRevolutPayment(Request $request, string $channel): ?array
    {
        return $this->verifyRevolutOrder($request, 'revolut', $channel);
    }

    /**
     * Standalone Revolut Pay button adapter.
     */
    private function createRevolutPayPayment(Request $request, Response $response): Response
    {
        return $this->createRevolutOrder($request, $response, 'revolutpay', 'revolut_pay');
    }

    private function verifyRevolutPayPayment(Request $request, string $channel): ?array
    {
        return $this->verifyRevolutOrder($request, 'revolutpay', $channel);
    }

    private function createRevolutOrder(
        Request $request,
        Response $response,
        string $gateway,
        string $checkout
    ): Response {
        $context = $this->paymentContextFromRequest($request, $gateway);
        $config = $this->revolutConfig($checkout === 'revolut_pay');
        $customer = array_filter([
            'email' => trim($context['email']),
            'full_name' => trim($context['username']),
        ], static fn (string $value): bool => $value !== '');

        $payload = [
            'amount' => $context['amount_minor'],
            'currency' => $context['currency'],
            'capture_mode' => 'automatic',
            'description' => $context['description'],
            'metadata' => [
                'foundry_gateway' => $gateway,
                'payment_context' => $context['token'],
            ],
            'merchant_order_data' => [
                'reference' => sprintf(
                    'Foundry-%s-%s-%s',
                    $gateway,
                    $context['invoice_id'] ?? $context['user_id'],
                    substr(hash('sha256', $context['token']), 0, 12)
                ),
            ],
        ];
        if ($customer !== []) {
            $payload['customer'] = $customer;
        }

        $order = $this->revolutRequest('POST', 'api/orders', ['json' => $payload]);
        $orderId = trim((string)($order['id'] ?? ''));
        $orderToken = trim((string)($order['token'] ?? $order['public_id'] ?? ''));
        if ($orderId === '' || $orderToken === '') {
            throw new \RuntimeException('Revolut did not return an order ID and token.');
        }

        $returnUrl = $this->appUrl(
            '/payment/' . $gateway . '/return?order_id=' . rawurlencode($orderId)
        );

        $this->clearPendingInvoice($context);

        return $this->jsonResponse($response, [
            'checkout' => $checkout,
            'embed_host' => $config['host'],
            'mode' => $config['mode'],
            'order_id' => $orderId,
            'order_token' => $orderToken,
            'public_key' => $checkout === 'revolut_pay' ? $config['public_key'] : null,
            'amount_minor' => $context['amount_minor'],
            'currency' => $context['currency'],
            'customer_name' => $context['username'],
            'customer_email' => $context['email'],
            'return_url' => $returnUrl,
        ]);
    }

    private function verifyRevolutOrder(
        Request $request,
        string $gateway,
        string $channel
    ): ?array {
        if ($channel === 'webhook') {
            $orderId = $this->revolutWebhookOrderId($request, $gateway);
            if ($orderId === null) {
                return null;
            }
        } else {
            $query = $request->getQueryParams();
            $orderId = trim((string)(
                $query['order_id']
                ?? $query['revolut_order_id']
                ?? $query['_rp_oid']
                ?? ''
            ));
            if ($orderId === '') {
                throw new \InvalidArgumentException('Missing Revolut order ID.');
            }
        }

        if (!preg_match('/^[0-9a-f-]{20,64}$/i', $orderId)) {
            throw new \InvalidArgumentException('Invalid Revolut order ID.');
        }

        $order = $this->revolutRequest(
            'GET',
            'api/orders/' . rawurlencode($orderId)
        );
        $orderGateway = strtolower(trim((string)(
            $order['metadata']['foundry_gateway']
            ?? ''
        )));
        if ($orderGateway !== $gateway) {
            // Both Foundry adapters may receive account-wide Revolut events.
            if ($channel === 'webhook') {
                return null;
            }
            throw new \InvalidArgumentException('Revolut payment gateway does not match.');
        }

        $type = strtolower(trim((string)($order['type'] ?? 'payment')));
        if ($type !== 'payment') {
            throw new \InvalidArgumentException('The Revolut order is not a payment.');
        }

        $providerStatus = strtolower(trim((string)($order['state'] ?? '')));
        $status = match ($providerStatus) {
            'completed' => 'paid',
            'failed' => 'failed',
            'cancelled', 'canceled' => 'cancelled',
            default => 'pending',
        };
        $token = trim((string)($order['metadata']['payment_context'] ?? ''));

        return $this->verifiedPayment(
            $gateway,
            trim((string)($order['id'] ?? $orderId)),
            $status,
            $this->amountFromMinor($order['amount'] ?? ''),
            (string)($order['currency'] ?? ''),
            $token
        );
    }

    private function revolutWebhookOrderId(Request $request, string $gateway): ?string
    {
        $secretName = $gateway === 'revolut'
            ? 'REVOLUT_CARD_WEBHOOK_SECRET'
            : 'REVOLUT_PAY_WEBHOOK_SECRET';
        $secret = trim((string)envi($secretName));
        $signature = trim($request->getHeaderLine('Revolut-Signature'));
        $timestamp = trim($request->getHeaderLine('Revolut-Request-Timestamp'));
        $rawBody = (string)$request->getBody();

        if ($secret === '' || $signature === '' || $timestamp === '') {
            throw new \InvalidArgumentException('Revolut webhook signing is not configured.');
        }
        if (!preg_match('/^\d{10,13}$/', $timestamp)) {
            throw new \InvalidArgumentException('Invalid Revolut webhook timestamp.');
        }

        $timestampSeconds = strlen($timestamp) === 13
            ? intdiv((int)$timestamp, 1000)
            : (int)$timestamp;
        if (abs(time() - $timestampSeconds) > 300) {
            throw new \InvalidArgumentException('Expired Revolut webhook timestamp.');
        }

        $expected = 'v1=' . hash_hmac(
            'sha256',
            'v1.' . $timestamp . '.' . $rawBody,
            $secret
        );
        $valid = false;
        foreach (explode(',', $signature) as $candidate) {
            if (hash_equals($expected, trim($candidate))) {
                $valid = true;
                break;
            }
        }
        if (!$valid) {
            throw new \InvalidArgumentException('Invalid Revolut webhook signature.');
        }

        try {
            $payload = json_decode($rawBody, true, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \InvalidArgumentException(
                'Invalid Revolut webhook payload.',
                0,
                $exception
            );
        }
        if (!is_array($payload)) {
            throw new \InvalidArgumentException('Invalid Revolut webhook payload.');
        }
        if (strtoupper(trim((string)($payload['event'] ?? ''))) !== 'ORDER_COMPLETED') {
            return null;
        }

        $webhookData = is_array($payload['data'] ?? null) ? $payload['data'] : [];
        $orderId = trim((string)($payload['order_id'] ?? $webhookData['order_id'] ?? ''));
        if ($orderId === '') {
            throw new \InvalidArgumentException('Missing Revolut webhook order ID.');
        }

        return $orderId;
    }

    private function revolutRequest(string $method, string $path, array $options = []): array
    {
        $config = $this->revolutConfig();
        $options['headers'] = array_merge([
            'Accept' => 'application/json',
            'Authorization' => 'Bearer ' . $config['secret_key'],
            'Revolut-Api-Version' => $config['api_version'],
        ], $options['headers'] ?? []);

        try {
            $apiResponse = (new Client([
                'base_uri' => $config['host'] . '/',
                'timeout' => 15,
            ]))->request($method, ltrim($path, '/'), $options);
        } catch (\GuzzleHttp\Exception\GuzzleException $exception) {
            $message = 'Revolut API request failed.';
            if ($exception instanceof \GuzzleHttp\Exception\RequestException
                && $exception->hasResponse()
            ) {
                $errorBody = (string)$exception->getResponse()->getBody();
                $error = json_decode($errorBody, true);
                $apiMessage = '';
                if (is_array($error)) {
                    if (is_string($error['message'] ?? null)) {
                        $apiMessage = trim($error['message']);
                    } elseif (is_string($error['error'] ?? null)) {
                        $apiMessage = trim($error['error']);
                    } elseif (is_array($error['error'] ?? null)) {
                        $apiMessage = trim((string)($error['error']['message'] ?? ''));
                    }
                }
                if ($apiMessage !== '') {
                    $message .= ' ' . $apiMessage;
                }
            }
            throw new \RuntimeException($message, 0, $exception);
        }

        try {
            $data = json_decode(
                $apiResponse->getBody()->getContents(),
                true,
                64,
                JSON_THROW_ON_ERROR
            );
        } catch (\JsonException $exception) {
            throw new \RuntimeException('Revolut returned invalid JSON.', 0, $exception);
        }
        if (!is_array($data)) {
            throw new \RuntimeException('Revolut returned an invalid API response.');
        }

        return $data;
    }

    private function revolutConfig(bool $requirePublicKey = false): array
    {
        $secretKey = trim((string)envi('REVOLUT_SECRET_KEY'));
        $publicKey = trim((string)envi('REVOLUT_PUBLIC_KEY'));
        $apiVersion = trim((string)envi('REVOLUT_API_VERSION')) ?: '2024-09-01';
        $sandboxValue = strtolower(trim((string)envi('REVOLUT_SANDBOX')));
        $sandbox = in_array($sandboxValue, ['1', 'true', 'yes', 'on'], true);

        if ($secretKey === '') {
            throw new \RuntimeException('REVOLUT_SECRET_KEY is not configured.');
        }
        if ($requirePublicKey && $publicKey === '') {
            throw new \RuntimeException('REVOLUT_PUBLIC_KEY is not configured.');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $apiVersion)) {
            throw new \RuntimeException('REVOLUT_API_VERSION is invalid.');
        }

        return [
            'secret_key' => $secretKey,
            'public_key' => $publicKey,
            'api_version' => $apiVersion,
            'mode' => $sandbox ? 'sandbox' : 'prod',
            'host' => $sandbox
                ? 'https://sandbox-merchant.revolut.com'
                : 'https://merchant.revolut.com',
        ];
    }

    private function createPlataPayment(Request $request, Response $response): Response
    {
        $context = $this->paymentContextFromRequest($request, 'plata');
        if ($context['currency'] !== 'UAH') {
            throw new \InvalidArgumentException('Plata supports UAH payments only.');
        }

        $payload = [
            'amount' => $context['amount_minor'],
            'ccy' => 980,
            'merchantPaymInfo' => [
                'reference' => $context['token'],
                'destination' => $context['description'],
                'comment' => $context['description'],
                'basketOrder' => [[
                    'name' => $context['description'],
                    'qty' => 1,
                    'sum' => $context['amount_minor'],
                    'total' => $context['amount_minor'],
                    'unit' => 'шт.',
                    'code' => (string)($context['invoice_id'] ?? 0),
                ]],
            ],
            'redirectUrl' => $this->appUrl(
                '/payment/plata/return?context=' . rawurlencode($context['token'])
            ),
            'webHookUrl' => $this->appUrl('/payment/plata/webhook'),
            'validity' => 86400,
            'paymentType' => 'debit',
        ];

        $apiResponse = (new Client(['timeout' => 15]))->request(
            'POST',
            'https://api.monobank.ua/api/merchant/invoice/create',
            [
                'headers' => [
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                    'X-Token' => (string)envi('PLATA_TOKEN'),
                ],
                'json' => $payload,
            ]
        );
        $data = json_decode(
            $apiResponse->getBody()->getContents(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (empty($data['invoiceId']) || empty($data['pageUrl'])) {
            throw new \RuntimeException('Plata did not return an invoice ID and checkout URL.');
        }

        $this->clearPendingInvoice($context);

        return $this->jsonResponse($response, [
            'url' => (string)$data['pageUrl'],
            'invoice_id' => (string)$data['invoiceId'],
        ]);
    }

    private function verifyPlataPayment(Request $request, string $channel): array
    {
        $query = $request->getQueryParams();
        $contextToken = trim((string)($query['context'] ?? ''));
        $invoiceId = trim((string)(
            $query['invoiceId']
            ?? $query['invoice_id']
            ?? ''
        ));

        if ($channel === 'webhook') {
            $payload = json_decode((string)$request->getBody(), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($payload)) {
                throw new \InvalidArgumentException('Invalid Plata webhook payload.');
            }
            $invoiceId = trim((string)($payload['invoiceId'] ?? ''));
        }

        if ($invoiceId === '') {
            if ($contextToken !== '') {
                return $this->pendingPayment('plata', $contextToken);
            }
            throw new \InvalidArgumentException('Missing Plata invoice ID.');
        }

        $data = $this->plataFetchStatus($invoiceId);
        $token = trim((string)(
            $data['reference']
            ?? $data['merchantPaymInfo']['reference']
            ?? ''
        ));
        if ($channel === 'return' && $contextToken !== '' && !hash_equals($contextToken, $token)) {
            throw new \InvalidArgumentException('Plata payment context does not match.');
        }
        $providerStatus = strtolower((string)($data['status'] ?? ''));
        $status = match ($providerStatus) {
            'success' => 'paid',
            'failure' => 'failed',
            'expired', 'reversed' => 'cancelled',
            default => 'pending',
        };

        $currency = match ((int)($data['ccy'] ?? 0)) {
            980 => 'UAH',
            default => throw new \InvalidArgumentException('Unsupported Plata currency.'),
        };

        return $this->verifiedPayment(
            'plata',
            (string)($data['invoiceId'] ?? $invoiceId),
            $status,
            $this->amountFromMinor($data['amount'] ?? ''),
            $currency,
            $token
        );
    }

    private function plataFetchStatus(string $invoiceId): array
    {
        $apiResponse = (new Client(['timeout' => 15]))->request(
            'GET',
            'https://api.monobank.ua/api/merchant/invoice/status',
            [
                'headers' => ['X-Token' => (string)envi('PLATA_TOKEN')],
                'query' => ['invoiceId' => $invoiceId],
            ]
        );
        $data = json_decode(
            $apiResponse->getBody()->getContents(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (!is_array($data) || empty($data['invoiceId'])) {
            throw new \RuntimeException('Plata returned an invalid status response.');
        }

        return $data;
    }

    private function createAdyenPayment(Request $request, Response $response): Response
    {
        $context = $this->paymentContextFromRequest($request, 'adyen');
        $apiResponse = (new Client([
            'base_uri' => rtrim((string)envi('ADYEN_BASE_URI'), '/') . '/',
            'timeout' => 15,
        ]))->request('POST', 'sessions', [
            'headers' => [
                'X-API-Key' => (string)envi('ADYEN_API_KEY'),
                'Content-Type' => 'application/json',
            ],
            'json' => [
                'amount' => [
                    'currency' => $context['currency'],
                    'value' => $context['amount_minor'],
                ],
                'merchantAccount' => (string)envi('ADYEN_MERCHANT_ID'),
                'reference' => $context['token'],
                'returnUrl' => $this->appUrl('/payment/adyen/return'),
                'mode' => 'hosted',
                'themeId' => (string)envi('ADYEN_THEME_ID'),
            ],
        ]);
        $data = json_decode(
            $apiResponse->getBody()->getContents(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (empty($data['url'])) {
            throw new \RuntimeException('Adyen did not return a checkout URL.');
        }

        $this->clearPendingInvoice($context);

        return $this->jsonResponse($response, ['url' => (string)$data['url']]);
    }

    private function verifyAdyenPayment(Request $request, string $channel): array
    {
        if ($channel === 'webhook') {
            $this->verifyAdyenBasicAuth($request);
            $data = json_decode((string)$request->getBody(), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data)) {
                throw new \InvalidArgumentException('Invalid Adyen webhook payload.');
            }
            $hmac = new \Adyen\Util\HmacSignature();
            $hmacKey = trim((string)envi('ADYEN_HMAC_KEY'));
            $payments = [];
            $items = $data['notificationItems'] ?? null;
            if (!is_array($items) || $items === []) {
                throw new \InvalidArgumentException('Invalid Adyen webhook payload.');
            }

            foreach ($items as $wrapper) {
                $item = $wrapper['NotificationRequestItem'] ?? null;
                if (
                    !is_array($item)
                    || empty($item['additionalData']['hmacSignature'])
                    || !$hmac->isValidNotificationHMAC($hmacKey, $item)
                ) {
                    throw new \InvalidArgumentException('Invalid Adyen HMAC signature.');
                }
                if (($item['eventCode'] ?? '') !== 'AUTHORISATION') {
                    continue;
                }

                $payments[] = $this->verifiedPayment(
                    'adyen',
                    (string)($item['pspReference'] ?? ''),
                    ($item['success'] ?? 'false') === 'true' ? 'paid' : 'failed',
                    $this->amountFromMinor($item['amount']['value'] ?? ''),
                    (string)($item['amount']['currency'] ?? ''),
                    (string)($item['merchantReference'] ?? '')
                );
            }

            return $payments;
        }

        $query = $request->getQueryParams();
        $sessionId = trim((string)($query['sessionId'] ?? ''));
        $sessionResult = trim((string)($query['sessionResult'] ?? ''));
        if ($sessionId === '' || $sessionResult === '') {
            throw new \InvalidArgumentException('Missing Adyen session result.');
        }

        $apiResponse = (new Client([
            'base_uri' => rtrim((string)envi('ADYEN_BASE_URI'), '/') . '/',
            'timeout' => 15,
        ]))->request('GET', 'sessions/' . rawurlencode($sessionId), [
            'query' => ['sessionResult' => $sessionResult],
            'headers' => ['X-API-Key' => (string)envi('ADYEN_API_KEY')],
        ]);
        $data = json_decode(
            $apiResponse->getBody()->getContents(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $providerStatus = strtolower((string)($data['status'] ?? ''));
        $payment = $data['payments'][0] ?? [];
        $resultCode = strtolower((string)($payment['resultCode'] ?? ''));
        $status = match (true) {
            $providerStatus === 'completed' && $resultCode === 'authorised' => 'paid',
            $providerStatus === 'completed' => 'failed',
            $providerStatus === 'refused' => 'failed',
            in_array($providerStatus, ['canceled', 'expired'], true) => 'cancelled',
            default => 'pending',
        };
        $token = (string)($data['reference'] ?? $payment['reference'] ?? '');
        $reference = (string)($payment['pspReference'] ?? $sessionId);

        if ($status !== 'paid' && empty($payment['amount'])) {
            return $this->pendingPayment('adyen', $token, $reference, $status);
        }

        return $this->verifiedPayment(
            'adyen',
            $reference,
            $status,
            $this->amountFromMinor($payment['amount']['value'] ?? ''),
            (string)($payment['amount']['currency'] ?? ''),
            $token
        );
    }

    private function verifyAdyenBasicAuth(Request $request): void
    {
        $username = trim((string)envi('ADYEN_BASIC_AUTH_USER'));
        $password = (string)envi('ADYEN_BASIC_AUTH_PASS');
        if ($username === '' || $password === '') {
            throw new \InvalidArgumentException('Adyen webhook authentication is not configured.');
        }

        $authorization = $request->getHeaderLine('Authorization');
        $expected = 'Basic ' . base64_encode($username . ':' . $password);

        if ($authorization === '' || !hash_equals($expected, $authorization)) {
            throw new \InvalidArgumentException('Invalid Adyen webhook credentials.');
        }
    }

    private function createNowPayment(Request $request, Response $response): Response
    {
        $context = $this->paymentContextFromRequest($request, 'now');
        $data = [
            'price_amount' => (float)$context['amount'],
            'price_currency' => strtolower($context['currency']),
            'order_id' => $context['token'],
            'order_description' => $context['description'],
            'ipn_callback_url' => $this->appUrl('/payment/now/webhook'),
            'success_url' => $this->appUrl(
                '/payment/now/return?context=' . rawurlencode($context['token'])
            ),
            'cancel_url' => $this->cancelUrl($context),
        ];

        $apiResponse = (new Client(['timeout' => 15]))->request(
            'POST',
            'https://api.nowpayments.io/v1/invoice',
            [
                'headers' => [
                    'x-api-key' => (string)envi('NOW_API_KEY'),
                    'Content-Type' => 'application/json',
                ],
                'json' => $data,
            ]
        );
        $result = json_decode(
            $apiResponse->getBody()->getContents(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $url = trim((string)($result['invoice_url'] ?? ''));

        if ($url === '') {
            throw new \RuntimeException('NOWPayments did not return a checkout URL.');
        }

        $this->clearPendingInvoice($context);

        return $this->jsonResponse($response, ['url' => $url]);
    }

    private function verifyNowPayment(Request $request, string $channel): array
    {
        if ($channel === 'webhook') {
            $raw = (string)$request->getBody();
            $signature = strtolower(trim($request->getHeaderLine('x-nowpayments-sig')));
            $secret = trim((string)envi('NOW_IPN_SECRET'));
            if ($secret === '' || $signature === '') {
                throw new \InvalidArgumentException('NOWPayments IPN signing is not configured.');
            }

            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data)) {
                throw new \InvalidArgumentException('Invalid NOWPayments payload.');
            }
            $signedData = $this->sortKeysRecursively($data);
            $canonical = json_encode(
                $signedData,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
            );
            $expected = hash_hmac('sha512', $canonical, $secret);
            if (!hash_equals($expected, $signature)) {
                throw new \InvalidArgumentException('Invalid NOWPayments signature.');
            }
        } else {
            $query = $request->getQueryParams();
            $paymentId = trim((string)($query['paymentId'] ?? $query['payment_id'] ?? ''));
            $contextToken = trim((string)($query['context'] ?? ''));

            if ($paymentId === '') {
                if ($contextToken !== '') {
                    return $this->pendingPayment('now', $contextToken);
                }
                throw new \InvalidArgumentException('Missing NOWPayments payment ID.');
            }

            $apiResponse = (new Client(['timeout' => 15]))->request(
                'GET',
                'https://api.nowpayments.io/v1/payment/' . rawurlencode($paymentId),
                ['headers' => ['x-api-key' => (string)envi('NOW_API_KEY')]]
            );
            $data = json_decode(
                $apiResponse->getBody()->getContents(),
                true,
                512,
                JSON_THROW_ON_ERROR
            );
        }

        $providerStatus = strtolower((string)($data['payment_status'] ?? ''));
        $status = match ($providerStatus) {
            'finished' => 'paid',
            'failed', 'refunded' => 'failed',
            'expired' => 'cancelled',
            default => 'pending',
        };

        return $this->verifiedPayment(
            'now',
            (string)($data['payment_id'] ?? ''),
            $status,
            $data['price_amount'] ?? '',
            (string)($data['price_currency'] ?? ''),
            (string)($data['order_id'] ?? '')
        );
    }

    private function createNickyPayment(Request $request, Response $response): Response
    {
        $context = $this->paymentContextFromRequest($request, 'nicky');
        $asset = match ($context['currency']) {
            'USD' => 'USD.USD',
            'EUR' => 'EUR.EUR',
            default => throw new \InvalidArgumentException(
                'Nicky supports USD and EUR payments only.'
            ),
        };

        $data = [
            'blockchainAssetId' => $asset,
            'amountExpectedNative' => (float)$context['amount'],
            'billDetails' => [
                'invoiceReference' => strtoupper(bin2hex(random_bytes(5))),
                'description' => $context['description'] . ' [ctx:' . $context['token'] . ']',
            ],
            'requester' => [
                'email' => $context['email'],
                'name' => $context['username'],
            ],
            'sendNotification' => true,
            'successUrl' => $this->appUrl(
                '/payment/nicky/return?context=' . rawurlencode($context['token'])
            ),
            'cancelUrl' => $this->cancelUrl($context),
        ];

        $apiResponse = (new Client(['timeout' => 15]))->request(
            'POST',
            'https://api-public.pay.nicky.me/api/public/PaymentRequestPublicApi/create',
            [
                'headers' => [
                    'x-api-key' => (string)envi('NICKY_API_KEY'),
                    'Content-Type' => 'application/json',
                ],
                'json' => $data,
            ]
        );
        $result = json_decode(
            $apiResponse->getBody()->getContents(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $shortId = trim((string)($result['bill']['shortId'] ?? ''));

        if ($shortId === '') {
            throw new \RuntimeException('Nicky did not return a payment ID.');
        }

        $_SESSION['nicky_short_id'] = $shortId;
        $this->clearPendingInvoice($context);

        return $this->jsonResponse($response, [
            'url' => 'https://pay.nicky.me/home?paymentId=' . rawurlencode($shortId),
        ]);
    }

    private function verifyNickyPayment(Request $request, string $channel): array
    {
        if ($channel === 'webhook') {
            throw new \InvalidArgumentException(
                'Nicky webhook verification is unavailable for this API integration.'
            );
        }

        $query = $request->getQueryParams();
        $queryToken = trim((string)($query['context'] ?? ''));
        $shortId = trim((string)(
            $query['shortId']
            ?? $query['paymentId']
            ?? $_SESSION['nicky_short_id']
            ?? ''
        ));
        unset($_SESSION['nicky_short_id']);

        if ($shortId === '') {
            if ($queryToken !== '') {
                return $this->pendingPayment('nicky', $queryToken);
            }
            throw new \InvalidArgumentException('Missing Nicky payment ID.');
        }

        $apiResponse = (new Client(['timeout' => 15]))->request(
            'GET',
            'https://api-public.pay.nicky.me/api/public/PaymentRequestPublicApi/get-by-short-id',
            [
                'headers' => [
                    'x-api-key' => (string)envi('NICKY_API_KEY'),
                    'Content-Type' => 'application/json',
                ],
                'query' => ['shortId' => $shortId],
            ]
        );
        $data = json_decode(
            $apiResponse->getBody()->getContents(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $description = (string)($data['bill']['description'] ?? '');
        preg_match('/\[ctx:([A-Za-z0-9._-]+)\]/', $description, $matches);
        $token = (string)($matches[1] ?? '');
        if ($queryToken !== '' && $token !== '' && !hash_equals($queryToken, $token)) {
            throw new \InvalidArgumentException('Nicky payment context does not match.');
        }
        $providerStatus = strtolower((string)($data['status'] ?? ''));
        $status = match ($providerStatus) {
            'finished' => 'paid',
            'none', 'paymentvalidationrequired', 'paymentpending' => 'pending',
            default => 'failed',
        };

        if ($status !== 'paid' && $token === '') {
            return $this->pendingPayment(
                'nicky',
                $queryToken,
                (string)($data['id'] ?? $shortId),
                $status
            );
        }

        $asset = (string)(
            $data['blockchainAssetId']
            ?? $data['bill']['blockchainAssetId']
            ?? ''
        );
        $currency = $asset !== '' ? strtoupper(explode('.', $asset)[0]) : '';
        if ($currency === '') {
            $currency = $this->decodePaymentContext('nicky', $token)['currency'];
        }

        return $this->verifiedPayment(
            'nicky',
            (string)($data['id'] ?? $shortId),
            $status,
            $data['amountNative'] ?? '',
            $currency,
            $token
        );
    }

    private function paymentContextFromRequest(Request $request, string $gateway): array
    {
        $userId = filter_var(
            $_SESSION['auth_user_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        $registrarId = filter_var(
            $_SESSION['auth_registrar_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );
        if ($userId === false || $registrarId === false) {
            throw new \InvalidArgumentException('You must be signed in to create a payment.');
        }

        $db = $this->container->get('db');
        $user = $db->selectRow(
            'SELECT u.id, u.email, u.username
             FROM users u
             JOIN registrar_users ru ON ru.user_id = u.id
             WHERE u.id = ? AND ru.registrar_id = ? LIMIT 1',
            [$userId, $registrarId]
        );
        if (!$user) {
            throw new \InvalidArgumentException('Payment user is not linked to this registrar.');
        }

        $currency = strtoupper(trim((string)$_SESSION['_currency']));
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \InvalidArgumentException('The account currency is invalid.');
        }

        $post = $request->getParsedBody();
        $post = is_array($post) ? $post : [];
        $postedAmount = trim((string)($post['amount'] ?? ''));

        $type = 'deposit';
        $invoiceId = null;
        $amount = $this->normalizeAmount($postedAmount);
        $description = 'Account balance deposit';

        $amountMinor = $this->amountToMinor($amount);
        // Payment context stores the registrar ID for webhook settlement;
        // the signed-in panel user is validated through registrar_users above.
        $token = $this->encodePaymentContext($gateway, [
            'user_id' => $registrarId,
            'type' => $type,
            'invoice_id' => $invoiceId,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
        ]);

        return [
            'token' => $token,
            'user_id' => $registrarId,
            'type' => $type,
            'invoice_id' => $invoiceId,
            'amount' => $amount,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'description' => $description,
            'email' => (string)($user['email'] ?? ''),
            'username' => (string)($user['username'] ?? ''),
        ];
    }

    private function encodePaymentContext(string $gateway, array $context): string
    {
        $payload = implode('.', [
            '1',
            $this->base36Encode((int)$context['user_id']),
            $context['type'] === 'invoice' ? 'i' : 'd',
            $this->base36Encode((int)($context['invoice_id'] ?? 0)),
            $this->base36Encode((int)$context['amount_minor']),
            strtoupper((string)$context['currency']),
            $this->base64UrlEncode(random_bytes(8)),
        ]);
        $signature = $this->base64UrlEncode(substr(
            hash_hmac('sha256', $payload, $this->paymentContextKey($gateway), true),
            0,
            12
        ));

        return $payload . '.' . $signature;
    }

    private function decodePaymentContext(string $gateway, string $token): array
    {
        $parts = explode('.', trim($token));
        if (count($parts) !== 8) {
            throw new \InvalidArgumentException('Invalid payment context.');
        }

        $signature = array_pop($parts);
        $payload = implode('.', $parts);
        $expected = $this->base64UrlEncode(substr(
            hash_hmac('sha256', $payload, $this->paymentContextKey($gateway), true),
            0,
            12
        ));
        if (!hash_equals($expected, $signature) || $parts[0] !== '1') {
            throw new \InvalidArgumentException('Invalid payment context signature.');
        }

        $type = match ($parts[2]) {
            'i' => 'invoice',
            'd' => 'deposit',
            default => throw new \InvalidArgumentException('Invalid payment type.'),
        };
        $registrarId = $this->base36Decode($parts[1]);
        $invoiceId = $this->base36Decode($parts[3]);
        $amountMinor = $this->base36Decode($parts[4]);
        $currency = strtoupper($parts[5]);

        if (
            $registrarId < 1
            || $amountMinor < 1
            || !preg_match('/^[A-Z]{3}$/', $currency)
            || ($type === 'invoice' && $invoiceId < 1)
            || ($type === 'deposit' && $invoiceId !== 0)
        ) {
            throw new \InvalidArgumentException('Invalid payment context values.');
        }

        return [
            'user_id' => $registrarId,
            'type' => $type,
            'invoice_id' => $type === 'invoice' ? $invoiceId : null,
            'amount' => $this->amountFromMinor($amountMinor),
            'currency' => $currency,
        ];
    }

    private function verifiedPayment(
        string $gateway,
        string $reference,
        string $status,
        mixed $amount,
        string $currency,
        string $token
    ): array {
        $context = $this->decodePaymentContext($gateway, $token);
        $amount = $this->normalizeAmount($amount);
        $currency = strtoupper(trim($currency));

        if ($amount !== $context['amount'] || $currency !== $context['currency']) {
            throw new \RuntimeException('Gateway amount or currency does not match the payment context.');
        }
        if (!in_array($status, ['paid', 'pending', 'failed', 'cancelled'], true)) {
            throw new \InvalidArgumentException('Invalid gateway payment status.');
        }
        if ($reference === '') {
            throw new \InvalidArgumentException('Missing gateway payment reference.');
        }

        return [
            'gateway' => $gateway,
            'gateway_reference' => $reference,
            'status' => $status,
            'user_id' => $context['user_id'],
            'invoice_id' => $context['invoice_id'],
            'type' => $context['type'],
            'amount' => $context['amount'],
            'currency' => $context['currency'],
            'redirect_url' => $this->paymentRedirect($context),
        ];
    }

    private function pendingPayment(
        string $gateway,
        string $token,
        string $reference = '',
        string $status = 'pending'
    ): array {
        $context = $this->decodePaymentContext($gateway, $token);

        return [
            'gateway' => $gateway,
            'gateway_reference' => $reference !== ''
                ? $reference
                : 'pending-' . substr(hash('sha256', $token), 0, 32),
            'status' => $status,
            'user_id' => $context['user_id'],
            'invoice_id' => $context['invoice_id'],
            'type' => $context['type'],
            'amount' => $context['amount'],
            'currency' => $context['currency'],
            'redirect_url' => $this->paymentRedirect($context),
        ];
    }

    private function paymentRedirect(array $context): string
    {
        if ($context['type'] !== 'invoice') {
            return '/deposit';
        }

        $invoice = $this->container->get('db')->selectRow(
            'SELECT invoice_number
             FROM invoices
             WHERE id = ? AND user_id = ?
             LIMIT 1',
            [$context['invoice_id'], $context['user_id']]
        );

        return $invoice
            ? '/invoice/' . rawurlencode((string)$invoice['invoice_number'])
            : '/invoices';
    }

    private function paymentGatewayEnabled(string $gateway): bool
    {
        $enabled = array_map(
            static fn (string $value): string => strtolower(trim($value)),
            explode(',', (string)envi('ENABLED_GATEWAYS'))
        );

        return in_array($gateway, $enabled, true) && $this->paymentSecret($gateway) !== '';
    }

    private function paymentResults(array $result): array
    {
        if ($result === []) {
            return [];
        }

        return array_is_list($result) ? $result : [$result];
    }

    private function paymentSecret(string $gateway): string
    {
        $secret = match ($gateway) {
            'stripe' => envi('STRIPE_SECRET_KEY'),
            'liqpay' => envi('LIQPAY_PRIVATE_KEY'),
            'revolut', 'revolutpay' => envi('REVOLUT_SECRET_KEY'),
            'plata' => envi('PLATA_TOKEN'),
            'adyen' => envi('ADYEN_HMAC_KEY'),
            'now' => envi('NOW_API_KEY'),
            'nicky' => envi('NICKY_API_KEY'),
            default => null,
        };
        $secret = trim((string)$secret);

        // Older installations may still contain the original sample values.
        return in_array($secret, [
            'stripe-secret-key',
            'sk_your_sandbox_secret_key',
            'liqpay-private-key',
            'plata-token',
            'adyen-hmac-key',
            'now-api-key',
            'nicky-api-key'
        ], true) ? '' : $secret;
    }

    private function paymentContextKey(string $gateway): string
    {
        $secret = $this->paymentSecret($gateway);
        if ($secret === '') {
            throw new \RuntimeException('Payment gateway secret is not configured.');
        }

        return hash('sha256', 'foundry-payment-context:' . $gateway . ':' . $secret, true);
    }

    private function normalizeAmount(mixed $value): string
    {
        $value = trim((string)$value);
        if (!preg_match('/^(\d{1,10})(?:\.(\d{1,8}))?$/', $value, $parts)) {
            throw new \InvalidArgumentException('Invalid payment amount.');
        }

        $fraction = $parts[2] ?? '';
        if (strlen($fraction) > 2 && trim(substr($fraction, 2), '0') !== '') {
            throw new \InvalidArgumentException('Payment amount has more than two decimal places.');
        }

        $whole = ltrim($parts[1], '0');
        $whole = $whole === '' ? '0' : $whole;
        $amount = $whole . '.' . str_pad(substr($fraction, 0, 2), 2, '0');

        if ($amount === '0.00') {
            throw new \InvalidArgumentException('Payment amount must be positive.');
        }

        return $amount;
    }

    private function amountToMinor(string $amount): int
    {
        [$whole, $fraction] = explode('.', $amount);

        return ((int)$whole * 100) + (int)$fraction;
    }

    private function amountFromMinor(mixed $minor): string
    {
        $minor = trim((string)$minor);
        if (!preg_match('/^\d{1,12}$/', $minor) || (int)$minor < 1) {
            throw new \InvalidArgumentException('Invalid gateway amount.');
        }

        $value = (int)$minor;

        return intdiv($value, 100) . '.' . str_pad((string)($value % 100), 2, '0');
    }

    private function base36Encode(int $value): string
    {
        if ($value < 0) {
            throw new \InvalidArgumentException('Invalid payment context number.');
        }
        if ($value === 0) {
            return '0';
        }

        $alphabet = '0123456789abcdefghijklmnopqrstuvwxyz';
        $encoded = '';
        while ($value > 0) {
            $encoded = $alphabet[$value % 36] . $encoded;
            $value = intdiv($value, 36);
        }

        return $encoded;
    }

    private function base36Decode(string $value): int
    {
        if ($value === '' || !preg_match('/^[0-9a-z]+$/', $value)) {
            throw new \InvalidArgumentException('Invalid payment context number.');
        }

        $decoded = 0;
        foreach (str_split($value) as $character) {
            $digit = strpos('0123456789abcdefghijklmnopqrstuvwxyz', $character);
            if ($digit === false || $decoded > intdiv(PHP_INT_MAX - $digit, 36)) {
                throw new \InvalidArgumentException('Payment context number is too large.');
            }
            $decoded = ($decoded * 36) + $digit;
        }

        return $decoded;
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function sortKeysRecursively(array $data): array
    {
        foreach ($data as &$value) {
            if (is_array($value)) {
                $value = $this->sortKeysRecursively($value);
            }
        }
        unset($value);

        if (!array_is_list($data)) {
            ksort($data);
        }

        return $data;
    }

    private function clearPendingInvoice(array $context): void
    {
        if ($context['type'] === 'invoice') {
            unset($_SESSION['pending_invoice_amount'], $_SESSION['pending_invoice_id']);
        }
    }

    private function appUrl(string $path): string
    {
        return rtrim((string)envi('APP_URL'), '/') . $path;
    }

    private function cancelUrl(array $context): string
    {
        return $this->appUrl('/payment-cancel?type=' . $context['type']);
    }

    private function jsonResponse(Response $response, array $payload, int $status = 200): Response
    {
        $response->getBody()->write(json_encode(
            $payload,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        ));

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }

    private function paymentErrorResponse(Response $response, \Throwable $exception): Response
    {
        $message = envi('APP_ENV') === 'local'
            ? $exception->getMessage()
            : 'We encountered an issue while creating your payment.';

        return $this->jsonResponse($response, ['error' => $message], 502);
    }

    /**
     * Settle first, then provision outside the payment transaction.
     *
     * This may run more than once because both the browser return and webhook can
     * report the same payment. provisionService() must therefore be idempotent.
     */
    private function processPaidPayment(array $payment): void
    {
        $this->settlePayment($payment);
    }

    /**
     * Persist a payment that has already been verified by a gateway adapter.
     *
     * Required keys: gateway, gateway_reference, status, user_id, type,
     * amount and currency. invoice_id is also required when type is invoice.
     */
    private function settlePayment(array $payment): void
    {
        $gateway = strtolower(trim((string)($payment['gateway'] ?? '')));
        $reference = trim((string)($payment['gateway_reference'] ?? ''));
        $status = strtolower(trim((string)($payment['status'] ?? '')));
        $paymentType = strtolower(trim((string)($payment['type'] ?? '')));
        $currency = strtoupper(trim((string)($payment['currency'] ?? '')));
        $amountInput = trim((string)($payment['amount'] ?? ''));
        $registrarId = filter_var(
            $payment['user_id'] ?? null,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,31}$/', $gateway)) {
            throw new \InvalidArgumentException('Invalid payment gateway.');
        }
        if ($reference === '' || strlen($reference) > 128 || preg_match('/[\x00-\x1F\x7F]/', $reference)) {
            throw new \InvalidArgumentException('Invalid gateway payment reference.');
        }
        if ($status !== 'paid') {
            throw new \LogicException('Only verified paid payments can be settled.');
        }
        if (!in_array($paymentType, ['invoice', 'deposit'], true)) {
            throw new \InvalidArgumentException('Invalid payment type.');
        }
        if ($registrarId === false) {
            throw new \InvalidArgumentException('Invalid payment user.');
        }
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new \InvalidArgumentException('Invalid payment currency.');
        }
        if (!preg_match('/^(\d{1,10})(?:\.(\d{1,2}))?$/', $amountInput, $amountParts)) {
            throw new \InvalidArgumentException('Invalid payment amount.');
        }

        $wholeAmount = ltrim($amountParts[1], '0');
        $wholeAmount = $wholeAmount === '' ? '0' : $wholeAmount;
        $fractionAmount = str_pad($amountParts[2] ?? '', 2, '0');
        $amount = $wholeAmount . '.' . $fractionAmount;
        if ($amount === '0.00') {
            throw new \InvalidArgumentException('Payment amount must be positive.');
        }

        $invoiceId = 0;
        if ($paymentType === 'invoice') {
            $invoiceId = filter_var(
                $payment['invoice_id'] ?? null,
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]
            );
            if ($invoiceId === false) {
                throw new \InvalidArgumentException('Invoice payment requires a valid invoice ID.');
            }
        }

        $transactionType = $paymentType === 'deposit' ? 'credit' : 'debit';
        $description = $paymentType === 'invoice'
            ? "Payment for Invoice #{$invoiceId}"
            : 'Account balance deposit';

        $matchesPayment = static function ($row) use (
            $registrarId,
            $amount
        ): bool {
            return is_array($row)
                && (int)($row['registrar_id'] ?? 0) === $registrarId
                && number_format(
                    (float)($row['amount'] ?? 0),
                    2,
                    '.',
                    ''
                ) === $amount;
        };

        $db = $this->container->get('db');

        try {
            $db->beginTransaction();

            $existing = $db->selectRow(
                'SELECT *
                 FROM payment_history
                 WHERE gateway = ? AND gateway_reference = ?
                 LIMIT 1',
                [$gateway, $reference]
            );

            if ($existing) {
                if (!$matchesPayment($existing)) {
                    throw new \RuntimeException('Gateway reference was already used for another payment.');
                }

                $db->commit();
                return;
            }

            $registrar = $db->selectRow(
                'SELECT id, currency FROM registrar WHERE id = ? LIMIT 1 FOR UPDATE',
                [$registrarId]
            );

            if (!$registrar) {
                throw new \RuntimeException('Payment registrar was not found.');
            }

            $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s.v');

            // Insert first: the unique gateway/reference pair is the idempotency lock.
            $db->insert(
                'statement',
                [
                    'registrar_id' => $registrarId,
                    'date' => $now,
                    'command' => 'create',
                    'domain_name' => 'deposit',
                    'length_in_months' => 0,
                    'fromS' => $now,
                    'toS' => $now,
                    'amount' => $amount
                ]
            );

            $db->insert(
                'payment_history',
                [
                    'registrar_id' => $registrarId,
                    'date' => $now,
                    'description' => 'registrar balance deposit via ' . ucfirst($gateway) . ' (' . $reference . ')',
                    'amount' => $amount,
                    'gateway' => $gateway,
                    'gateway_reference' => $reference
                ]
            );
                        
            if (!creditRegistrarBalance($db, $registrarId, $amount)) {
                throw new \RuntimeException('Payment balance update failed.');
            }

            $db->commit();
        } catch (\Throwable $exception) {
            if ($db->isTransactionActive()) {
                $db->rollBack();
            }

            // A concurrent webhook may have won the unique-key race.
            $existing = $db->selectRow(
                'SELECT *
                 FROM payment_history
                 WHERE gateway = ? AND gateway_reference = ?
                 LIMIT 1',
                [$gateway, $reference]
            );
            if ($matchesPayment($existing)) {
                return;
            }

            throw $exception;
        }
    }
    
    public function cancel(Request $request, Response $response)
    {
        return view($response,'admin/financials/cancel.twig');
    }
}
