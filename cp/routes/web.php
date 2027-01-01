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

use App\Controllers\Auth\AuthController;
use App\Controllers\Auth\PasswordController;
use App\Controllers\HomeController;
use App\Controllers\DomainsController;
use App\Controllers\ApplicationsController;
use App\Controllers\ContactsController;
use App\Controllers\HostsController;
use App\Controllers\LogsController;
use App\Controllers\RegistrarsController;
use App\Controllers\RegistrarPriceGroupController;
use App\Controllers\UsersController;
use App\Controllers\FinancialsController;
use App\Controllers\ReportsController;
use App\Controllers\ProfileController;
use App\Controllers\SystemController;
use App\Controllers\SupportController;
use App\Controllers\MaintenanceController;
use App\Controllers\DapiController;
use App\Controllers\OnboardingController;
use App\Controllers\RegistryApiController;
use App\Middleware\AuthMiddleware;
use App\Middleware\GuestMiddleware;
use Slim\Exception\HttpNotFoundException;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Response;
use Tqdev\PhpCrudApi\Api;
use Tqdev\PhpCrudApi\Config\Config;

$app->get('/', HomeController::class .':index')->setName('index');
// Public application, status and signing; access is controlled by the feature guard above.
$app->get('/onboarding', OnboardingController::class . ':index');
$app->post('/onboarding', OnboardingController::class . ':submit');
$app->get('/onboarding/application/{token}', OnboardingController::class . ':status');
$app->post('/onboarding/application/{token}/hide', OnboardingController::class . ':hide');
$app->post('/onboarding/application/{token}/pay', OnboardingController::class . ':pay');
$app->get('/onboarding/payment/{token}/return', OnboardingController::class . ':paymentReturn');
$app->get('/onboarding/contract/{token}', OnboardingController::class . ':contract');
$app->get('/onboarding/contract/{token}/pdf', OnboardingController::class . ':signedPdf');
$app->post('/onboarding/contract/{token}', OnboardingController::class . ':sign');
// Controller enforces Registry's existing admin session/role; POST actions use CP CSRF.
$app->get('/onboarding/admin', OnboardingController::class . ':admin');
$app->get('/onboarding/admin/{id}', OnboardingController::class . ':review');
$app->post('/onboarding/admin/{id}/{action:approve|reject}', OnboardingController::class . ':action');
$app->post('/payment/{gateway}/webhook', FinancialsController::class . ':paymentWebhook')->setName('payment.webhook');
$app->map(['GET', 'POST'], '/payment/{gateway}/return', FinancialsController::class . ':paymentReturn')->setName('payment.return');

$app->group('', function ($route) {
    $route->get('/login', AuthController::class . ':createLogin')->setName('login');
    $route->map(['GET', 'POST'], '/login/verify', AuthController::class . ':verify2FA')->setName('verify2FA');
    $route->post('/login', AuthController::class . ':login');
    $route->post('/webauthn/login/challenge', AuthController::class . ':getLoginChallenge')->setName('webauthn.login.challenge');
    $route->post('/webauthn/login/verify', AuthController::class . ':verifyLogin')->setName('webauthn.login.verify');
    $route->get('/forgot-password', PasswordController::class . ':createForgotPassword')->setName('forgot.password');
    $route->post('/forgot-password', PasswordController::class . ':forgotPassword');
    $route->get('/reset-password', PasswordController::class.':resetPassword')->setName('reset.password');
    $route->get('/update-password', PasswordController::class.':createUpdatePassword')->setName('update.password');
    $route->post('/update-password', PasswordController::class.':updatePassword');
    $route->post('/webhook/sumsub', ContactsController::class .':webhookSumsub')->setName('webhookSumsub');
})->add(new GuestMiddleware($container));

$app->group('', function ($route) {
    $route->get('/dashboard', HomeController::class .':dashboard')->setName('home');

    $route->get('/domains', DomainsController::class .':listDomains')->setName('listDomains');
    $route->map(['GET', 'POST'], '/domain/check', DomainsController::class . ':checkDomain')->setName('checkDomain');
    $route->map(['GET', 'POST'], '/domain/create', DomainsController::class . ':createDomain')->setName('createDomain');
    $route->get('/domain/view/{domain}', DomainsController::class . ':viewDomain')->setName('viewDomain');
    $route->get('/domain/history/{domain}', DomainsController::class . ':historyDomain')->setName('historyDomain');
    $route->get('/domain/update/{domain}', DomainsController::class . ':updateDomain')->setName('updateDomain');
    $route->post('/domain/update', DomainsController::class . ':updateDomainProcess')->setName('updateDomainProcess');
    $route->post('/domain/change-registrar', DomainsController::class . ':changeDomainRegistrar')->setName('changeDomainRegistrar');
    $route->post('/domain/deletesecdns', DomainsController::class . ':domainDeleteSecdns')->setName('domainDeleteSecdns');
    $route->post('/domain/deletehost', DomainsController::class . ':domainDeleteHost')->setName('domainDeleteHost');
    $route->map(['GET', 'POST'], '/domain/renew/{domain}', DomainsController::class . ':renewDomain')->setName('renewDomain');
    $route->map(['GET', 'POST'], '/domain/delete/{domain}', DomainsController::class . ':deleteDomain')->setName('deleteDomain');
    $route->map(['GET', 'POST'], '/domain/restore/{domain}', DomainsController::class . ':restoreDomain')->setName('restoreDomain');
    $route->map(['GET', 'POST'], '/domain/report/{domain}', DomainsController::class . ':reportDomain')->setName('reportDomain');
    
    $route->get('/applications', ApplicationsController::class .':listApplications')->setName('listApplications');
    $route->map(['GET', 'POST'], '/application/create', ApplicationsController::class . ':createApplication')->setName('createApplication');
    $route->get('/application/view/{application}', ApplicationsController::class . ':viewApplication')->setName('viewApplication');
    $route->get('/application/update/{application}', ApplicationsController::class . ':updateApplication')->setName('updateApplication');
    $route->post('/application/update', ApplicationsController::class . ':updateApplicationProcess')->setName('updateApplicationProcess');
    $route->post('/application/deletehost', ApplicationsController::class . ':applicationDeleteHost')->setName('applicationDeleteHost');
    $route->map(['GET', 'POST'], '/application/approve/{application}', ApplicationsController::class . ':approveApplication')->setName('approveApplication');
    $route->map(['GET', 'POST'], '/application/reject/{application}', ApplicationsController::class . ':rejectApplication')->setName('rejectApplication');
    $route->map(['GET', 'POST'], '/application/delete/{application}', ApplicationsController::class . ':deleteApplication')->setName('deleteApplication');

    $route->get('/transfers', DomainsController::class . ':listTransfers')->setName('listTransfers');
    $route->get('/transfers/data', DomainsController::class . ':transferData')->setName('transferData');
    $route->map(['GET', 'POST'], '/transfer/request', DomainsController::class . ':requestTransfer')->setName('requestTransfer');
    $route->post('/transfer/approve/{domain}', DomainsController::class . ':approveTransfer')->setName('approveTransfer');
    $route->post('/transfer/reject/{domain}', DomainsController::class . ':rejectTransfer')->setName('rejectTransfer');
    $route->post('/transfer/cancel/{domain}', DomainsController::class . ':cancelTransfer')->setName('cancelTransfer');

    $route->get('/contacts', ContactsController::class .':listContacts')->setName('listContacts');
    $route->map(['GET', 'POST'], '/contact/create', ContactsController::class . ':createContact')->setName('createContact');
    $route->map(['GET', 'POST'], '/contact/create-api', ContactsController::class . ':createContactApi')->setName('createContactApi');
    $route->get('/contact/view/{contact}', ContactsController::class . ':viewContact')->setName('viewContact');
    $route->get('/contact/history/{contact}', ContactsController::class . ':historyContact')->setName('historyContact');
    $route->get('/contact/update/{contact}', ContactsController::class . ':updateContact')->setName('updateContact');
    $route->get('/contact/validate/{contact}', ContactsController::class . ':validateContact')->setName('validateContact');
    $route->post('/contact/update', ContactsController::class . ':updateContactProcess')->setName('updateContactProcess');
    $route->post('/contact/approve', ContactsController::class . ':approveContact')->setName('approveContact');
    $route->post('/contact/identity', ContactsController::class . ':identityContact')->setName('identityContact');
    $route->map(['GET', 'POST'], '/contact/delete/{contact}', ContactsController::class . ':deleteContact')->setName('deleteContact');
    
    $route->get('/hosts', HostsController::class .':listHosts')->setName('listHosts');
    $route->map(['GET', 'POST'], '/host/create', HostsController::class . ':createHost')->setName('createHost');
    $route->get('/host/view/{host}', HostsController::class . ':viewHost')->setName('viewHost');
    $route->get('/host/history/{host}', HostsController::class . ':historyHost')->setName('historyHost');
    $route->get('/host/update/{host}', HostsController::class . ':updateHost')->setName('updateHost');
    $route->post('/host/update', HostsController::class . ':updateHostProcess')->setName('updateHostProcess');
    $route->map(['GET', 'POST'], '/host/delete/{host}', HostsController::class . ':deleteHost')->setName('deleteHost');

    $route->get('/registrars', RegistrarsController::class .':view')->setName('registrars');
    $route->map(['GET', 'POST'], '/registrar/create', RegistrarsController::class . ':create')->setName('registrarcreate');
    $route->get('/registrar/view/{registrar}', RegistrarsController::class . ':viewRegistrar')->setName('viewRegistrar');
    $route->get('/registrar/history/{registrar}', RegistrarsController::class . ':historyRegistrar')->setName('historyRegistrar');
    $route->get('/registrar/update/{registrar}', RegistrarsController::class . ':updateRegistrar')->setName('updateRegistrar');
    $route->get('/registrar/pricing/{registrar}', RegistrarsController::class . ':customPricingView')->setName('customPricingView');
    $route->map(['POST', 'DELETE'], '/registrar/updatepricing/{registrar}', RegistrarsController::class . ':updateCustomPricing')->setName('updateCustomPricing');
    $route->post('/registrar/update', RegistrarsController::class . ':updateRegistrarProcess')->setName('updateRegistrarProcess');
    $route->get('/registrar', RegistrarsController::class .':registrar')->setName('registrar');
    $route->map(['GET', 'POST'], '/registrar/api-key', RegistryApiController::class . ':key')->setName('registrar.apiKey');
    $route->map(['GET', 'POST'], '/registrar/api-key/{registrar}', RegistryApiController::class . ':key');
    $route->map(['GET', 'POST'], '/registrar/edit', RegistrarsController::class .':editRegistrar')->setName('editRegistrar');
    $route->get('/registrar/check', RegistrarsController::class . ':oteCheck')->setName('oteCheck');
    $route->map(['GET', 'POST'], '/registrar/transfer', RegistrarsController::class . ':transferRegistrar')->setName('transferRegistrar');
    $route->map(['GET', 'POST'], '/registrar/process', RegistrarsController::class . ':transferRegistrarProcess')->setName('transferRegistrarProcess');
    $route->get('/registrar/impersonate/{registrar}', RegistrarsController::class . ':impersonateRegistrar')->setName('impersonateRegistrar');
    $route->get('/leave_impersonation', RegistrarsController::class . ':leave_impersonation')->setName('leave_impersonation');
    $route->map(['GET', 'POST'], '/registrars/notify', RegistrarsController::class .':notifyRegistrars')->setName('notifyRegistrars');

    $route->get('/registrars/price-groups',        [RegistrarPriceGroupController::class, 'index'])->setName('listGroups');
    $route->get('/registrars/price-groups/new',    [RegistrarPriceGroupController::class, 'create'])->setName('createGroup');
    $route->get('/registrars/price-groups/apply',  [RegistrarPriceGroupController::class, 'showApplyForm'])->setName('applyGroup');
    $route->post('/registrars/price-groups/apply', [RegistrarPriceGroupController::class, 'apply']);
    $route->get('/registrars/price-groups/{id}',   [RegistrarPriceGroupController::class, 'edit']);
    $route->post('/registrars/price-groups/save',  [RegistrarPriceGroupController::class, 'save']);

    $route->get('/users', UsersController::class .':listUsers')->setName('listUsers');
    $route->map(['GET', 'POST'], '/user/create', UsersController::class . ':createUser')->setName('createUser');
    $route->get('/user/update/{user}', UsersController::class . ':updateUser')->setName('updateUser');
    $route->post('/user/update', UsersController::class . ':updateUserProcess')->setName('updateUserProcess');
    $route->get('/user/impersonate/{user}', UsersController::class . ':impersonateUser')->setName('impersonateUser');

    $route->get('/settings/epp-activity', LogsController::class .':view')->setName('epp-activity');
    $route->get('/poll', LogsController::class .':poll')->setName('poll');
    $route->get('/log', LogsController::class .':log')->setName('log');

    $route->get('/reports', ReportsController::class .':view')->setName('reports');
    $route->get('/domain/export', ReportsController::class .':exportDomains')->setName('exportDomains');
    $route->get('/application/export', ReportsController::class .':exportApplications')->setName('exportApplications');
    $route->get('/host/export', ReportsController::class .':exportHosts')->setName('exportHosts');
    $route->get('/contact/export', ReportsController::class .':exportContacts')->setName('exportContacts');
    $route->get('/registrars/export', ReportsController::class .':exportRegistrars')->setName('exportRegistrars');
    $route->get('/users/export', ReportsController::class .':exportUsers')->setName('exportUsers');
    $route->get('/epp-activity/export', ReportsController::class .':exportEppActivity')->setName('exportEppActivity');
    $route->get('/transactions/export', ReportsController::class .':exportTransactions')->setName('exportTransactions');
    $route->get('/settings/system-health', ReportsController::class .':serverHealth')->setName('serverHealth');
    $route->post('/clear-cache', ReportsController::class .':clearCache')->setName('clearCache');

    $route->get('/invoices', FinancialsController::class .':invoices')->setName('invoices');
    $route->get('/invoice/{invoice}', FinancialsController::class . ':viewInvoice')->setName('viewInvoice');
    $route->post('/invoice/{id:[0-9]+}/mark-paid', FinancialsController::class . ':markInvoicePaid')->setName('markInvoicePaid');
    $route->map(['GET', 'POST'], '/deposit', FinancialsController::class .':deposit')->setName('deposit');
    $route->post('/payment/{gateway}/create', FinancialsController::class . ':createPayment')->setName('payment.create');
    $route->map(['GET', 'POST'], '/payment-cancel', FinancialsController::class .':cancel')->setName('cancel');
    $route->get('/transactions', FinancialsController::class .':transactions')->setName('transactions');
    $route->get('/overview', FinancialsController::class .':overview')->setName('overview');

    $route->get('/settings', SystemController::class .':settings')->setName('settings');
    $route->map(['GET', 'POST'], '/settings/general', SystemController::class .':registry')->setName('registry');
    $route->map(['GET', 'POST'], '/registry/tld/create', SystemController::class .':createTld')->setName('createTld');
    $route->map(['GET', 'POST'], '/registry/tld/{tld}', SystemController::class . ':manageTld')->setName('manageTld');
    $route->get('/registry/tlds', SystemController::class .':listTlds')->setName('listTlds');
    $route->map(['GET', 'POST'], '/registry/reserved', SystemController::class .':manageReserved')->setName('manageReserved');
    $route->get('/registry/tokens', SystemController::class .':manageTokens')->setName('manageTokens');
    $route->get('/registry/tokens/generate', SystemController::class .':generateTokens')->setName('generateTokens');
    $route->get('/registry/tokens/update/{token}', SystemController::class . ':updateToken')->setName('updateToken');
    $route->post('/registry/tokens/update', SystemController::class . ':updateTokenProcess')->setName('updateTokenProcess');
    $route->map(['GET', 'POST'], '/registry/tokens/delete/{token}', SystemController::class . ':deleteToken')->setName('deleteToken');
    $route->get('/registry/promotion/{tld}', SystemController::class . ':viewPromo')->setName('viewPromo');
    $route->post('/registry/promotions', SystemController::class . ':managePromo')->setName('managePromo');
    $route->get('/registry/phases/{tld}', SystemController::class . ':viewPhases')->setName('viewPhases');
    $route->post('/registry/phases', SystemController::class . ':managePhases')->setName('managePhases');
    $route->get('/registry/idnexport/{script}', SystemController::class .':idnexport')->setName('idnexport');
    $route->map(['GET', 'POST'], '/registry/dnssec', SystemController::class . ':manageDnssec')->setName('manageDnssec');

    $route->get('/registry/maintenance', MaintenanceController::class . ':index')->setName('maintenance');
    $route->get('/registry/maintenance/create', MaintenanceController::class . ':create')->setName('createMaintenance');
    $route->post('/registry/maintenance/create', MaintenanceController::class . ':store')->setName('storeMaintenance');
    $route->get('/registry/maintenance/{id}/edit', MaintenanceController::class . ':edit')->setName('editMaintenance');
    $route->post('/registry/maintenance/{id}/{action:edit|notify|end|delete}', MaintenanceController::class . ':change')->setName('changeMaintenance');
    $route->get('/registry/maintenance/{id}', MaintenanceController::class . ':show')->setName('viewMaintenance');

    $route->get('/support', SupportController::class .':view')->setName('ticketview');
    $route->map(['GET', 'POST'], '/support/new', SupportController::class .':newticket')->setName('newticket');
    $route->get('/ticket/{ticket}', SupportController::class . ':viewTicket')->setName('viewTicket');
    $route->post('/support/reply', SupportController::class . ':replyTicket')->setName('replyTicket');
    $route->post('/support/status', SupportController::class . ':statusTicket')->setName('statusTicket');
    $route->post('/support/assign', SupportController::class . ':assignTicket')->setName('assignTicket');
    $route->post('/support/transfer', SupportController::class . ':transferTicket')->setName('transferTicket');
    $route->get('/support/docs', SupportController::class .':docs')->setName('docs');
    $route->get('/support/media', SupportController::class .':mediakit')->setName('mediakit');

    $route->get('/profile', ProfileController::class .':profile')->setName('profile');
    $route->post('/profile/2fa', ProfileController::class .':activate2fa')->setName('activate2fa');
    $route->post('/profile/logout-everywhere', ProfileController::class . ':logoutEverywhereElse')->setName('profile.logout.everywhere');
    $route->get('/webauthn/register/challenge', ProfileController::class . ':getRegistrationChallenge')->setName('webauthn.register.challenge');
    $route->post('/webauthn/register/verify', ProfileController::class . ':verifyRegistration')->setName('webauthn.register.verify');
    $route->post('/token-well', ProfileController::class .':tokenWell')->setName('tokenWell');

    $route->get('/mode', HomeController::class .':mode')->setName('mode');
    $route->post('/theme', HomeController::class . ':selectTheme')->setName('select.theme');
    $route->get('/lang', HomeController::class .':lang')->setName('lang');
    $route->get('/logout', AuthController::class . ':logout')->setName('logout');
    $route->post('/change-password', PasswordController::class . ':changePassword')->setName('change.password');

    $route->get('/dapi/domains', [DapiController::class, 'listDomains']);
    $route->get('/dapi/applications', [DapiController::class, 'listApplications']);
    $route->get('/dapi/payments', [DapiController::class, 'listPayments']);
    $route->get('/dapi/statements', [DapiController::class, 'listStatements']);
    $route->get('/dapi/domain/price', [DapiController::class, 'domainPrice']);
})->add(new AuthMiddleware($container));

if (strlen((string) envi('REGISTRY_API_JWT_SECRET', '')) >= 32) {
    $app->group('/registry-api', function ($route) {
        $route->get('/availability', RegistryApiController::class . ':availability');
        $route->get('/droplist', RegistryApiController::class . ':droplist');
        $route->get('/registrars', RegistryApiController::class . ':registrars');
    })->add(function ($request, $handler) use ($container) {
        $claims = $request->getAttribute('token'); // Decoded by JimTools middleware.
        if (is_array($claims) && ($claims['aud'] ?? null) === 'registry-api'
            && is_string($claims['sub'] ?? null) && ctype_digit($claims['sub'])
            && is_string($claims['jti'] ?? null)) {
            $stmt = $container->get('pdo')->prepare('SELECT api_key_id FROM registrar WHERE id = ?');
            $stmt->execute([$claims['sub']]);
            $stored = $stmt->fetchColumn();
            if (is_string($stored) && hash_equals($stored, $claims['jti'])) {
                // REMOTE_ADDR is supplied by the web server; do not trust user-supplied X-Forwarded-For.
                $ip = (string) ($request->getServerParams()['REMOTE_ADDR'] ?? '');
                $binary = @inet_pton($ip);
                if ($binary === false) {
                    return new Response(503, ['Content-Type' => 'application/json'], '{"error":"Client IP unavailable"}');
                }

                $stmt = $container->get('pdo')->prepare('SELECT addr FROM registrar_whitelist WHERE registrar_id = ?');
                $stmt->execute([$claims['sub']]);
                $whitelisted = false;
                foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $entry) {
                    [$address, $mask] = array_pad(explode('/', trim((string) $entry), 2), 2, null);
                    $network = @inet_pton($address);
                    if ($network === false || strlen($network) !== strlen($binary)) {
                        continue;
                    }
                    if ($mask === null) {
                        $whitelisted = ($network === $binary);
                    } elseif (ctype_digit($mask) && (int) $mask <= strlen($binary) * 8) {
                        $bytes = intdiv((int) $mask, 8);
                        $bits = (int) $mask % 8;
                        $whitelisted = substr($binary, 0, $bytes) === substr($network, 0, $bytes)
                            && (!$bits || ((ord($binary[$bytes]) ^ ord($network[$bytes])) & (255 << (8 - $bits))) === 0);
                    }
                    if ($whitelisted) {
                        break;
                    }
                }

                // Fixed one-minute buckets, atomic on Redis; count cache hits too.
                $ipLimit = $whitelisted ? 300 : 10;
                $registrarLimit = $whitelisted ? 1200 : 60;
                $minute = intdiv(time(), 60);
                $prefix = 'registry-api:limit:' . $claims['sub'] . ':' . ($whitelisted ? 'trusted' : 'external') . ':' . $minute . ':';
                $ipKey = $prefix . hash('sha256', $ip);
                $registrarKey = $prefix . 'total';
                try {
                    $redis = $container->get('redis');
                    $counts = $redis->multi()
                        ->incr($ipKey)->expire($ipKey, 120)
                        ->incr($registrarKey)->expire($registrarKey, 120)->exec();
                    if (!is_array($counts) || !isset($counts[0], $counts[2])) {
                        throw new \RuntimeException('Redis transaction failed');
                    }
                } catch (\Throwable $e) {
                    error_log('Registry API rate limit: ' . $e->getMessage());
                    return new Response(503, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], '{"error":"API temporarily unavailable"}');
                }
                if ($counts[0] > $ipLimit || $counts[2] > $registrarLimit) {
                    return new Response(429, [
                        'Content-Type' => 'application/json', 'Cache-Control' => 'no-store',
                        'Retry-After' => (string) (60 - time() % 60),
                    ], '{"error":"Rate limit exceeded"}');
                }

                // Shared server-side cache; auth and rate checks always run before a cache hit.
                $path = $request->getUri()->getPath();
                $ttl = match ($path) {
                    '/registry-api/availability' => 10,
                    '/registry-api/droplist' => 300,
                    '/registry-api/registrars' => 1800,
                    default => 0,
                };
                $domain = $request->getQueryParams()['domain'] ?? '';
                $cacheKey = 'registry-api:cache:v1:' . hash('sha256', $path . (
                    $path === '/registry-api/availability' && is_string($domain) ? ':' . strtolower(trim($domain)) : ''
                ));
                if ($ttl) {
                    try {
                        $cached = $redis->get($cacheKey);
                        if (is_string($cached)) {
                            return new Response(200, ['Content-Type' => 'application/json; charset=utf-8',
                                'Cache-Control' => 'no-store', 'X-Registry-Cache' => 'HIT'], $cached);
                        }
                    } catch (\Throwable $e) {
                        // Cache failure must not bypass the enforced rate limit or prevent a live lookup.
                    }
                }
                $response = $handler->handle($request);
                if ($ttl && $response->getStatusCode() === 200) {
                    $body = (string) $response->getBody();
                    if (strlen($body) <= 2097152) {
                        try {
                            $redis->setex($cacheKey, $ttl, $body);
                        } catch (\Throwable $e) {
                            // Caching is best-effort; the validated live response is still returned.
                        }
                    }
                }
                return $response;
            }
        }
        return new Response(401, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], '{"error":"Unauthorized"}');
    })->add(new \JimTools\JwtAuth\Middleware\JwtAuthentication(
        new \JimTools\JwtAuth\Options(isSecure: false), // HTTPS is enforced at the reverse proxy.
        new \JimTools\JwtAuth\Decoder\FirebaseDecoder(
            new \JimTools\JwtAuth\Secret((string) envi('REGISTRY_API_JWT_SECRET'), 'HS256')
        )
    ))->add(function ($request, $handler) {
        try {
            return $handler->handle($request);
        } catch (\JimTools\JwtAuth\Exceptions\AuthorizationException $e) {
            return new Response(401, ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store'], '{"error":"Unauthorized"}');
        }
    });
}

$app->any('/api[/{params:.*}]', function (
    ServerRequest $request,
    Response $response,
    $args
) use ($container) {
    $db = config('connections');
    if (config('default') == 'mysql') {
        $db_username = $db['mysql']['username'];
        $db_password = $db['mysql']['password'];
        $db_database = $db['mysql']['database'];
        $db_address = $db['mysql']['host'];
        $db_port = $db['mysql']['port'];
    } elseif (config('default') == 'pgsql') {
        $db_username = $db['pgsql']['username'];
        $db_password = $db['pgsql']['password'];
        $db_database = $db['pgsql']['database'];
        $db_address = $db['pgsql']['host'];
        $db_port = $db['pgsql']['port'];
    }
    // Only explicitly listed tables are readable by non-admins.
    $scopes = [
        'contact' => ['clid', 'auth_registrar_id'],
        'domain' => ['clid', 'auth_registrar_id'],
        'application' => ['clid', 'auth_registrar_id'],
        'host' => ['clid', 'auth_registrar_id'],
        'poll' => ['registrar_id', 'auth_registrar_id'],
        'invoices' => ['registrar_id', 'auth_registrar_id'],
        'registrar' => ['id', 'auth_registrar_id'],
        'payment_history' => ['registrar_id', 'auth_registrar_id'],
        'statement' => ['registrar_id', 'auth_registrar_id'],
        'support_tickets' => ['user_id', 'auth_user_id'],
        'users_audit' => ['user_id', 'auth_user_id'],
        'ticket_categories' => [], // Shared lookup for the support grid.
    ];
    $config = new Config([
        'driver' => config('default'),
        'username' => $db_username,
        'password' => $db_password,
        'database' => $db_database,
        'address' => $db_address,
        'port' => $db_port ?? null,
        'basePath' => '/api',
        'controllers' => 'records',
        'middlewares' => 'customization,dbAuth,authorization,sanitation,multiTenancy',
        'authorization.tableHandler' => function ($operation, $tableName) use ($scopes) {
            $restrictedTables = ['contact_authInfo', 'contact_authinfo', 'contact_postalInfo', 'contact_postalinfo', 'domain_authInfo', 'domain_authinfo', 'secdns', 'maintenance', 'registrar_onboarding'];
            // Maintenance writes must also create immutable EPP poll notifications.
            // Prevent generic CRUD from bypassing the MaintenanceController.
            if ($tableName === 'poll' && !in_array($operation, ['list', 'read'], true)) {
                return false;
            }
            if (in_array($tableName, $restrictedTables, true)) {
                return false;
            }
            if (($_SESSION['auth_roles'] ?? null) === 0) {
                return true;
            }
            if (!in_array($operation, ['list', 'read'], true) || !isset($scopes[$tableName])) {
                return false;
            }
            $scope = $scopes[$tableName];
            return $scope === [] || filter_var($_SESSION[$scope[1]] ?? null, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]) !== false;
        },
        'authorization.columnHandler' => function ($operation, $tableName, $columnName) {
            if ($tableName === 'support_tickets' && $columnName === 'assigned_to'
                && !in_array($operation, ['list', 'read'], true)
                && (int) ($_SESSION['auth_roles'] ?? -1) !== 0) {
                return false;
            }
            if ($tableName == 'registrar' && in_array($columnName, ['pw', 'api_key_id'], true)) {
                return false;
            }
            if ($tableName == 'users' && $columnName == 'password') {
                return false;
            }
            return true;
        },
        'sanitation.handler' => function ($operation, $tableName, $column, $value) {
            return is_string($value) ? strip_tags($value) : $value;
        },
        'customization.beforeHandler' => function ($operation, $tableName, $request, $environment) {
            if (!isset($_SESSION['auth_logged_in']) || $_SESSION['auth_logged_in'] !== true) {
                header('HTTP/1.1 401 Unauthorized');
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['error' => 'Authentication required']);
                exit;
            }
            $_SESSION['user'] = $_SESSION['auth_username'];
        },
        'customization.afterHandler' => function ($operation, $tableName, $response, $environment) {
            $bodyContent = (string) $response->getBody();
            $response->getBody()->rewind();
            $data = json_decode($bodyContent, true);

            if ($tableName == 'domain') {
                if (isset($data['records']) && is_array($data['records'])) {
                    foreach ($data['records'] as &$record) {
                        if (isset($record['name']) && stripos($record['name'], 'xn--') === 0) {
                            $record['name_o'] = $record['name'];
                            $record['name'] = idn_to_utf8($record['name'], 0, INTL_IDNA_VARIANT_UTS46);
                        } else {
                            $record['name_o'] = $record['name'];
                        }
                    }
                    unset($record);
                }
            }
            else if ($tableName == 'domain_tld') {
                if (isset($data['records']) && is_array($data['records'])) {
                    foreach ($data['records'] as &$record) {
                        if (isset($record['tld']) && stripos($record['tld'], '.xn--') === 0) {
                            $punycodeTld = ltrim($record['tld'], '.');
                            $record['tld_o'] = $record['tld'];
                            $record['tld'] = '.'.idn_to_utf8(strtolower($punycodeTld), 0, INTL_IDNA_VARIANT_UTS46);
                        } else {
                            $record['tld_o'] = $record['tld'];
                        }
                    }
                    unset($record);
                }
            }

            $modifiedBodyContent = json_encode($data, JSON_UNESCAPED_UNICODE);
            $stream = \Nyholm\Psr7\Stream::create($modifiedBodyContent);
            $response = $response->withBody($stream);
            $response = $response->withHeader('Content-Length', strlen($modifiedBodyContent));
            return $response;
        },
        'dbAuth.usersTable' => 'users',
        'dbAuth.usernameColumn' => 'email',
        'dbAuth.passwordColumn' => 'password',
        'dbAuth.returnedColumns' => 'email,roles_mask',
        'dbAuth.registerUser' => false,
        'multiTenancy.handler' => function ($operation, $tableName) use ($scopes) {
            if (($_SESSION['auth_roles'] ?? null) === 0) {
                return [];
            }
            $scope = $scopes[$tableName] ?? throw new \LogicException('Unmapped API table');
            if ($scope === []) {
                return [];
            }

            [$column, $sessionKey] = $scope;
            $id = filter_var($_SESSION[$sessionKey] ?? null, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new \LogicException('Missing API owner');
            }
            return [$column => $id];
        },
    ]);
    $api = new Api($config);
    $response = $api->handle($request);
    return $response;
});

$app->any('/log-api[/{params:.*}]', function (
    ServerRequest $request,
    Response $response,
    $args
) use ($container) {
    $db = config('connections');
    if (config('default') == 'mysql') {
        $db_username = $db['mysql']['username'];
        $db_password = $db['mysql']['password'];
        $db_address = $db['mysql']['host'];
        $db_port = $db['mysql']['port'];
    } elseif (config('default') == 'pgsql') {
        $db_username = $db['pgsql']['username'];
        $db_password = $db['pgsql']['password'];
        $db_address = $db['pgsql']['host'];
        $db_port = $db['pgsql']['port'];
    }
    // Only explicitly listed tables are readable by non-admins.
    $scopes = [
        'transaction_identifier' => ['registrar_id', 'auth_registrar_id'],
    ];
    $config = new Config([
        'driver' => config('default'),
        'username' => $db_username,
        'password' => $db_password,
        'database' => 'registryTransaction',
        'address' => $db_address,
        'port' => $db_port ?? null,
        'basePath' => '/log-api',
        'controllers' => 'records',
        'middlewares' => 'customization,dbAuth,authorization,multiTenancy',
        'authorization.tableHandler' => function ($operation, $tableName) use ($scopes) {
            if (($_SESSION['auth_roles'] ?? null) === 0) {
                return true;
            }
            if (!in_array($operation, ['list', 'read'], true) || !isset($scopes[$tableName])) {
                return false;
            }
            $scope = $scopes[$tableName];
            return $scope === [] || filter_var($_SESSION[$scope[1]] ?? null, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]) !== false;
        },
        'customization.beforeHandler' => function ($operation, $tableName, $request, $environment) {
            if (!isset($_SESSION['auth_logged_in']) || $_SESSION['auth_logged_in'] !== true) {
                header('HTTP/1.1 401 Unauthorized');
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['error' => 'Authentication required']);
                exit;
            }
            $_SESSION['user'] = $_SESSION['auth_username'];
        },
        'dbAuth.usersTable' => 'users',
        'dbAuth.usernameColumn' => 'email',
        'dbAuth.passwordColumn' => 'password',
        'dbAuth.returnedColumns' => 'email,roles_mask',
        'dbAuth.registerUser' => false,
        'multiTenancy.handler' => function ($operation, $tableName) use ($scopes) {
            if (($_SESSION['auth_roles'] ?? null) === 0) {
                return [];
            }
            $scope = $scopes[$tableName] ?? throw new \LogicException('Unmapped API table');
            if ($scope === []) {
                return [];
            }

            [$column, $sessionKey] = $scope;
            $id = filter_var($_SESSION[$sessionKey] ?? null, FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]]);
            if ($id === false) {
                throw new \LogicException('Missing API owner');
            }
            return [$column => $id];
        },
    ]);
    $api = new Api($config);
    $response = $api->handle($request);
    return $response;
});

$app->add(function (Psr\Http\Message\ServerRequestInterface $request, Psr\Http\Server\RequestHandlerInterface $handler) {
    try {
        return $handler->handle($request);
    } catch (HttpNotFoundException $e) {
        $responseFactory = new \Nyholm\Psr7\Factory\Psr17Factory();
        $response = $responseFactory->createResponse();
        return $response
            ->withHeader('Location', '/')
            ->withStatus(302);
    } catch (\Slim\Exception\HttpMethodNotAllowedException $e) {
        $responseFactory = new \Nyholm\Psr7\Factory\Psr17Factory();
        $response = $responseFactory->createResponse(405);

        $response->getBody()->write('Method Not Allowed');

        return $response
            ->withHeader('Allow', implode(', ', $e->getAllowedMethods()))
            ->withHeader('Content-Type', 'text/plain; charset=UTF-8');
    }
});
