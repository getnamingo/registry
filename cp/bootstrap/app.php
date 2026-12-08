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

use App\Lib\Logger;
use DI\Container;
use Slim\Csrf\Guard;
use Slim\Factory\AppFactory;
use Slim\Handlers\Strategies\RequestResponseArgs;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;
use Twig\TwigFunction;
use Gettext\Loader\PoLoader;
use Gettext\Translations;
use Punic\Language;

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');

ini_set('session.use_strict_mode', '1');
ini_set('session.use_cookies', '1');
ini_set('session.use_only_cookies', '1');
ini_set('session.use_trans_sid', '0');
ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_secure', '1');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.cookie_lifetime', '0');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/helper.php';

try {
    Dotenv\Dotenv::createImmutable(__DIR__. '/../')->load();
} catch (\Dotenv\Exception\InvalidPathException $e) {
    header('Content-Type: text/plain; charset=utf-8', true, 500);
    echo "Configuration error: .env file not found.\n";
    echo "Path: " . realpath(__DIR__ . '/../') . "\n";
    exit;
}

// Enable error display in details when APP_ENV=local
if (envi('APP_ENV')=='local') {
    Logger::systemLogs(true);
} else{
    Logger::systemLogs(false);
}

$container = new Container();
AppFactory::setContainer($container);
$app = AppFactory::create();

$responseFactory = $app->getResponseFactory();

$routeCollector = $app->getRouteCollector();
$routeCollector->setCacheFile(__DIR__ . '/../cache/routes.php');
$routeCollector->setDefaultInvocationStrategy(new RequestResponseArgs());
$routeParser = $app->getRouteCollector()->getRouteParser();

require_once __DIR__ . '/database.php';

$container->set('router', function () use ($routeParser) {
    return $routeParser;
});

$container->set('db', function () use ($db) {
    return $db;
});

$container->set('pdo', function () use ($pdo) {
    return $pdo;
});

$container->set('db_audit', function () use ($db_audit) {
    return $db_audit;
});

$container->set('pdo_audit', function () use ($pdo_audit) {
    return $pdo_audit;
});

$container->set('redis', function () {
    $redis = new Redis();
    $redis->connect('127.0.0.1', 6379, 0.5);
    return $redis;
});

$container->set('auth', function() {
    //$responseFactory = new \Nyholm\Psr7\Factory\Psr17Factory();
    //$response = $responseFactory->createResponse();
    //$autoLogout = new \Pinga\Auth\AutoLogout();
    //$autoLogout->watch(900, '/', null, 301, $response);

    return new \App\Auth\Auth;
});

$container->set('flash', function() {
    return new \Slim\Flash\Messages;
});

$container->set('view', function ($container) {
    $view = Twig::create(__DIR__ . '/../resources/views', [
        'cache' => __DIR__ . '/../cache',
    ]);
    $view->getEnvironment()->addGlobal('auth', [
        'isLogin' => $container->get('auth')->isLogin(),
        'user' => $container->get('auth')->user(),
    ]);

    // Known set of languages
    $allowedLanguages = ['en_US', 'uk_UA', 'jp_JP', 'fr_FR', 'pt_PT', 'es_ES', 'ar_SA'];

    if (isset($_SESSION['_lang']) && in_array($_SESSION['_lang'], $allowedLanguages)) {
        // Use regex to validate the format: two letters, underscore, two letters
        if (preg_match('/^[a-z]{2}_[A-Z]{2}$/', $_SESSION['_lang'])) {
            $desiredLanguage = $_SESSION['_lang'];
            $parts = explode('_', $_SESSION['_lang']);
            if (isset($parts[1])) {
                $uiLang = strtolower($parts[1]);
            }
        } else {
            $desiredLanguage = envi('LANG');
            $uiLang = envi('UI_LANG');
        }
    } else {
        $desiredLanguage = envi('LANG');
        $uiLang = envi('UI_LANG');
    }
    $lang_full = Language::getName($desiredLanguage, $uiLang);
    if ($uiLang === 'jp') {
        $lang = '日本語';
    } elseif ($uiLang === 'ua') {
        $lang = 'Українська';
    } elseif ($uiLang === 'ar') {
        $lang = 'العربية';
    } else {
        $lang = ucfirst(trim(strstr($lang_full, ' (', true)));
    }

    $languageFile = '../lang/' . $desiredLanguage . '/messages.po';
    if (!file_exists($languageFile)) {
        $desiredLanguage = 'en_US'; // Fallback
        $languageFile = '../lang/en_US/messages.po';
    }

    $loader = new PoLoader();
    $translations = $loader->loadFile($languageFile);

    $db = $container->get('db');
    $applicationsEnabled = $db->selectValue("SELECT value FROM settings WHERE name = 'launch_phases'") === 'on';
    $allocationTokens = $db->selectValue("SELECT value FROM settings WHERE name = 'allocationTokens'") === 'on';

    $view->getEnvironment()->addGlobal('applicationsEnabled', $applicationsEnabled);
    $view->getEnvironment()->addGlobal('allocationTokens', $allocationTokens);
    $view->getEnvironment()->addGlobal('uiLang', $uiLang);
    $view->getEnvironment()->addGlobal('lang', $lang);
    $view->getEnvironment()->addGlobal('_lang', substr($desiredLanguage, 0, 2));
    $view->getEnvironment()->addGlobal('flash', $container->get('flash'));

    $staticDir = realpath(__DIR__ . '/../public/static');
    if (file_exists($staticDir . '/logo.svg')) {
        $logoPath = '/static/logo.svg';
    } elseif (file_exists($staticDir . '/logo.png')) {
        $logoPath = '/static/logo.png';
    } else {
        $logoPath = '/static/logo.default.svg';
    }
    $view->getEnvironment()->addGlobal('logoPath', $logoPath);

    $view->getEnvironment()->addGlobal('screen_mode', $_SESSION['_screen_mode'] ?? 'light');
    $view->getEnvironment()->addGlobal('theme', $_SESSION['_theme'] ?? 'blue');
    $view->getEnvironment()->addGlobal(
        'minimum_data',
        envi('MINIMUM_DATA') === 'true' ? 'true' : 'false'
    );

    if (isset($_SESSION['auth_roles'])) {
        $view->getEnvironment()->addGlobal('roles', $_SESSION['auth_roles']);
    }
    $view->getEnvironment()->addFunction(new TwigFunction(
        'has_any_role',
        function (int $userRoles, array $requiredRoles): bool {
            // Special case: role 0 (admin)
            if ($userRoles === 0) {
                return in_array(0, $requiredRoles, true);
            }

            foreach ($requiredRoles as $role) {
                // Skip 0 because bitwise comparison cannot match it
                if ($role === 0) {
                    continue;
                }

                if (($userRoles & $role) !== 0) {
                    return true;
                }
            }

            return false;
        }
    ));

    // Fetch registrar currency and registry default currency
    $currency = 'EUR';
    $balance = null;

    if (isset($_SESSION['auth_user_id'])) {
        $db = $container->get('db');

        $userDataSql = "SELECT 
                            ru.registrar_id,
                            r.currency AS registrar_currency,
                            (SELECT value FROM settings WHERE name = 'currency' LIMIT 1) AS registry_currency
                        FROM registrar_users ru
                        LEFT JOIN registrar r ON ru.registrar_id = r.id
                        WHERE ru.user_id = ?
                        LIMIT 1";

        $result = $db->select($userDataSql, [$_SESSION['auth_user_id']]);

        $registrarId = null;
        $registrarCurrency = null;
        $registryCurrency = null;

        if (!empty($result)) {
            $registrarId = $result[0]['registrar_id'] ?? null;
            $registrarCurrency = $result[0]['registrar_currency'] ?? null;
            $registryCurrency = $result[0]['registry_currency'] ?? null;
        }

        if (empty($registryCurrency)) {
            $defaultCurrency = $db->select("SELECT value FROM settings WHERE name = 'currency' LIMIT 1");
            $registryCurrency = $defaultCurrency[0]['value'] ?? 'EUR';
        }

        $_SESSION['auth_registrar_id'] = $registrarId;
        $_SESSION['registry_currency'] = $registryCurrency;

        if (!empty($_SESSION['auth_roles']) && (int) $_SESSION['auth_roles'] !== 0) {
            $currency = $registrarCurrency ?: $registryCurrency;
            $balance = $db->selectValue('SELECT accountBalance FROM registrar WHERE id = ?', [ $registrarId ]);
        } else {
            $currency = $registryCurrency;
            $balance = null;
        }

        $_SESSION['_currency'] = $currency;
    } else {
        unset($_SESSION['auth_registrar_id'], $_SESSION['_currency']);
        $_SESSION['registry_currency'] = $_SESSION['registry_currency'] ?? 'EUR';
        $currency = $_SESSION['registry_currency'];
    }

    $view->getEnvironment()->addGlobal('currency', $currency);
    $view->getEnvironment()->addGlobal('balance', $balance);
    $isAdminImpersonation = $_SESSION['impersonator'] ?? false;
    $view->getEnvironment()->addGlobal('isAdminImpersonation', $isAdminImpersonation);

    $view->getEnvironment()->addFunction(new TwigFunction('__', function ($text) use ($translations) {
        $translation = $translations->find(null, $text);
        return $translation ? $translation->getTranslation() : $text;
    }));

    // Route
    $view->getEnvironment()->addFunction(new TwigFunction('route', function ($name) {
        return route($name);
    }));

    // Define the route_is function
    $routeIs = new \Twig\TwigFunction('route_is', function ($routeName) {
        return strpos($_SERVER['REQUEST_URI'], $routeName) !== false;
    });
    $view->getEnvironment()->addFunction($routeIs);

    // Assets
    $assets = new TwigFunction('assets', function ($location) {
        return assets($location);
    });
    $view->getEnvironment()->addFunction($assets);

    return $view;
});
$app->add(TwigMiddleware::createFromContainer($app));

$container->set('validator', function ($container) {
    return new App\Lib\Validator;
});

$container->set('csrf', function($container) use ($responseFactory) {
    return new Slim\Csrf\Guard($responseFactory);
});

$app->add(new \App\Middleware\AuditMiddleware($container));
$app->add(new \App\Middleware\ValidationErrorsMiddleware($container));
$app->add(new \App\Middleware\OldInputMiddleware($container));
$app->add(new \App\Middleware\CsrfViewMiddleware($container));

$csrfMiddleware = function ($request, $handler) use ($container) {
    $uri = $request->getUri();
    $path = $uri->getPath();
    $csrf = $container->get('csrf');

    // Skip CSRF for the specific path
    if ($path && preg_match('#^/payment/[a-z0-9_-]+/(?:return|webhook)$#', $path)) {
        return $handler->handle($request);
    }
    if ($path && $path === '/webauthn/register/verify') {
        return $handler->handle($request);
    }
    if ($path && $path === '/webauthn/login/challenge') {
        return $handler->handle($request);
    }
    if ($path && $path === '/webauthn/login/verify') {
        return $handler->handle($request);
    }
    if ($path && $path === '/domain/deletehost') {
        return $handler->handle($request);
    }
    if ($path && $path === '/domain/deletesecdns') {
        return $handler->handle($request);
    }
    if ($path && $path === '/application/deletehost') {
        return $handler->handle($request);
    }
    if ($path && $path === '/clear-cache') {
        return $handler->handle($request);
    }
    if (str_starts_with($path, '/registrar/updatepricing/')) {
        return $handler->handle($request);
    }
    if ($path && $path === '/token-well') {
        $csrf->generateToken();
        return $handler->handle($request);
    }

    // If not skipped, apply the CSRF Guard
    return $csrf->process($request, $handler);
};

$app->add($csrfMiddleware);

// Default-off public registrar onboarding. Guard even unmatched /onboarding paths.
$app->add(function ($request, $handler) use ($responseFactory) {
    $path = $request->getUri()->getPath();
    if (($path === '/onboarding' || str_starts_with($path, '/onboarding/'))
        && !filter_var(envi('REGISTRAR_ONBOARDING', 'false'), FILTER_VALIDATE_BOOLEAN)) {
        return $responseFactory->createResponse(302)->withHeader('Location', '/');
    }
    return $handler->handle($request);
});
$app->setBasePath(routePath());

require __DIR__ . '/../routes/web.php';