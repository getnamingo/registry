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
use RobThree\Auth\TwoFactorAuth;
use RobThree\Auth\Providers\Qr\BaconQrCodeProvider;
use App\Auth\Auth;

class ProfileController extends Controller
{
    private $webAuthn;

    public function __construct() {
        $this->webAuthn = null;
        if (envi('WEB_AUTHN_ENABLED') === 'true') {
            $this->webAuthn = new \lbuchs\WebAuthn\WebAuthn('Namingo', envi('APP_DOMAIN'));
        }
    }

    public function profile(Request $request, Response $response)
    {
        global $container;

        $username = $_SESSION['auth_username'];
        $email = $_SESSION['auth_email'];
        $userId = $_SESSION['auth_user_id'];
        $status = $_SESSION['auth_status'];

        $db = $container->get('db');
        
        $qrCodeProvider = new BaconQRCodeProvider($borderWidth = 0, $backgroundColour = '#ffffff', $foregroundColour = '#000000', $format = 'svg');
        $tfa = new TwoFactorAuth(
            issuer: "Namingo",
            qrcodeprovider: $qrCodeProvider,
        );

        $secret = $tfa->createSecret(160, true);
        $qrcodeDataUri = $tfa->getQRCodeImageAsDataUri($email, $secret);
        
        if ($status == 0) {
            $status = "Confirmed";
        } else {
            $status = "Unknown";
        }

        $roles = $_SESSION['auth_roles'];
        if ($roles == 0) {
            $role = "Administrator";
        } else if ($roles == 4) {
            $role = "Registrar";
        } else if ($roles == 6) {
            $role = "Registrar Assistant";
        } else {
            $role = "Unknown";
        }

        $csrfName = $container->get('csrf')->getTokenName();
        $csrfValue = $container->get('csrf')->getTokenValue();
        
        $_SESSION['2fa_secret'] = $secret;
        
        $is_2fa_activated = $db->selectValue(
            'SELECT tfa_enabled FROM users WHERE id = ? LIMIT 1',
            [$userId]
        );
        $is_weba_activated = $db->select(
            'SELECT * FROM users_webauthn WHERE user_id = ? ORDER BY created_at DESC LIMIT 5',
            [$userId]
        );
        $isWebAuthnEnabled = (envi('WEB_AUTHN_ENABLED') === 'true') ? true : false;

        if ($is_2fa_activated) {
            return view($response,'admin/profile/profile.twig',['email' => $email, 'username' => $username, 'status' => $status, 'role' => $role, 'csrf_name' => $csrfName, 'csrf_value' => $csrfValue, 'isWebaEnabled' => false]);
        } else if ($is_weba_activated) {
            return view($response,'admin/profile/profile.twig',['email' => $email, 'username' => $username, 'status' => $status, 'role' => $role, 'qrcodeDataUri' => $qrcodeDataUri, 'secret' => $secret, 'csrf_name' => $csrfName, 'csrf_value' => $csrfValue, 'weba' => $is_weba_activated, 'isWebaEnabled' => $isWebAuthnEnabled]);
        } else {
            return view($response,'admin/profile/profile.twig',['email' => $email, 'username' => $username, 'status' => $status, 'role' => $role, 'qrcodeDataUri' => $qrcodeDataUri, 'secret' => $secret, 'csrf_name' => $csrfName, 'csrf_value' => $csrfValue, 'isWebaEnabled' => $isWebAuthnEnabled]);
        }

    }
    
    public function activate2fa(Request $request, Response $response)
    {
        global $container;
        
        if ($request->getMethod() === 'POST') {
            // Retrieve POST data
            $data = $request->getParsedBody();
            $db = $container->get('db');
            $verificationCode = $data['verificationCode'] ?? null;
            $userId = $_SESSION['auth_user_id'];
            $secret = $_SESSION['2fa_secret'];

            $csrfName = $container->get('csrf')->getTokenName();
            $csrfValue = $container->get('csrf')->getTokenValue();
            $username = $_SESSION['auth_username'];
            $email = $_SESSION['auth_email'];
            $status = $_SESSION['auth_status'];

            if ($status == 0) {
                $status = "Confirmed";
            } else {
                $status = "Unknown";
            }
            $roles = $_SESSION['auth_roles'];
            if ($roles == 0) {
                $role = "Admin";
            } else {
                $role = "Unknown";
            }
            
            try {
                $db->beginTransaction();
                $currentDateTime = new \DateTime();
                $currentDate = $currentDateTime->format('Y-m-d H:i:s.v'); // Current timestamp
                $db->insert(
                    'users_audit',
                    [
                        'user_id' => $_SESSION['auth_user_id'],
                        'user_event' => 'user.enable.2fa',
                        'user_resource' => 'control.panel',
                        'user_agent' => $_SERVER['HTTP_USER_AGENT'],
                        'user_ip' => get_client_ip(),
                        'user_location' => get_client_location(),
                        'event_time' => $currentDate,
                        'user_data' => null
                    ]
                );
                $db->update(
                    'users',
                    [
                        'tfa_secret' => $secret,
                        'tfa_enabled' => envi('DB_DRIVER') === 'pgsql' ? true : 1,
                        'auth_method' => '2fa',
                        'backup_codes' => null
                    ],
                    [
                        'id' => $userId
                    ]
                );
                $db->commit();
            } catch (Exception $e) {
                $db->rollBack();
                $container->get('flash')->addMessage('error', 'Database failure: ' . $e->getMessage());
                return $response->withHeader('Location', '/profile')->withStatus(302);
            }
            $container->get('flash')->addMessage('success', '2FA for your user has been activated successfully');
            return $response->withHeader('Location', '/profile')->withStatus(302);
        }
    }

    public function getRegistrationChallenge(Request $request, Response $response)
    {
        global $container;

        if ($this->webAuthn === null) {
            $response->getBody()->write(json_encode(['success' => false, 'msg' => 'WebAuthn is disabled.']));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(404);
        }

        $userName = $_SESSION['auth_username'];
        $userEmail = $_SESSION['auth_email'];
        $userId = $_SESSION['auth_user_id'];
        $registrations = $container->get('db')->select(
            'SELECT credential_id FROM users_webauthn WHERE user_id = ?',
            [$userId]
        ) ?: [];
        $credentialIds = [];
        foreach ($registrations as $registration) {
            $credentialId = base64_decode($registration['credential_id'], true);
            if ($credentialId !== false) {
                $credentialIds[] = $credentialId;
            }
        }

        $hexUserId = dechex($userId);
        // Ensure even length for the hexadecimal string
        if(strlen($hexUserId) % 2 != 0){
            $hexUserId = '0' . $hexUserId;
        }
        $createArgs = $this->webAuthn->getCreateArgs(\hex2bin($hexUserId), $userEmail, $userName, 60*5, 'preferred', 'required', null, $credentialIds);

        $response->getBody()->write(json_encode($createArgs));
        $_SESSION['webauthn_registration'] = [
            'challenge' => ($this->webAuthn->getChallenge())->getBinaryString(),
            'user_id' => $userId,
            'expires_at' => time() + 300
        ];
        
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store');
    }
    
    public function verifyRegistration(Request $request, Response $response)
    {
        global $container;

        try {
            if ($this->webAuthn === null) {
                throw new \RuntimeException('WebAuthn is disabled.');
            }

            $ceremony = $_SESSION['webauthn_registration'] ?? null;
            unset($_SESSION['webauthn_registration']);

            $userName = $_SESSION['auth_username'];
            $userEmail = $_SESSION['auth_email'];
            $userId = $_SESSION['auth_user_id'];
            if (
                !is_array($ceremony)
                || (int) ($ceremony['user_id'] ?? 0) !== (int) $userId
                || (int) ($ceremony['expires_at'] ?? 0) < time()
            ) {
                throw new \RuntimeException('WebAuthn registration challenge is invalid or expired.');
            }

            $data = json_decode($request->getBody()->getContents(), null, 512, JSON_THROW_ON_ERROR);

            // Decode the incoming data
            $clientDataJSON = validateWebAuthnClientData((string) ($data->clientDataJSON ?? ''));
            $attestationObject = base64_decode((string) ($data->attestationObject ?? ''), true);
            if ($attestationObject === false) {
                throw new \InvalidArgumentException('Invalid WebAuthn attestation data.');
            }

            // Retrieve the challenge from the session
            $challenge = $ceremony['challenge'];

            // Process the WebAuthn response
            $credential = $this->webAuthn->processCreate($clientDataJSON, $attestationObject, $challenge, true, true, false);
            if (strlen($credential->credentialId) > 1023) {
                throw new \RuntimeException('WebAuthn credential ID is too long.');
            }

            // add user infos
            $credential->userId = $userId;
            $credential->userName = $userEmail;
            $credential->userDisplayName = $userName;

            // Store the credential data in the database
            $db = $container->get('db');
            $counter = is_null($credential->signatureCounter) ? 0 : $credential->signatureCounter;
            $credentialId = base64_encode($credential->credentialId);
            if ($db->selectValue('SELECT id FROM users_webauthn WHERE credential_id = ? LIMIT 1', [$credentialId])) {
                throw new \RuntimeException('This WebAuthn credential is already registered.');
            }

            $db->beginTransaction();
            try {
                $db->insert(
                    'users_webauthn',
                    [
                        'user_id' => $userId,
                        'credential_id' => $credentialId,
                        'public_key' => $credential->credentialPublicKey,
                        'attestation_object' => base64_encode($attestationObject),
                        'user_agent' => $_SERVER['HTTP_USER_AGENT'] ?? '',
                        'sign_count' => $counter
                    ]
                );
                $db->update(
                    'users',
                    [
                        'auth_method' => 'webauthn'
                    ],
                    [
                        'id' => $userId
                    ]
                );
                $db->commit();
            } catch (\Throwable $e) {
                $db->rollBack();
                throw $e;
            }

            $msg = 'Registration success.';
            if ($credential->rootValid === false) {
                $msg = 'Registration ok, but certificate does not match any of the selected root ca.';
            }

            $return = new \stdClass();
            $return->success = true;
            $return->msg = $msg;

            // Send success response
            $response->getBody()->write(json_encode($return));
            return $response->withHeader('Content-Type', 'application/json');
        } catch (\Throwable $e) {
            // Handle error, return an appropriate response
            $response->getBody()->write(json_encode(['success' => false, 'msg' => $e->getMessage()]));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }
    }

    public function logoutEverywhereElse(Request $request, Response $response)
    {
        global $container;
        $db = $container->get('db');
        
        $currentDateTime = new \DateTime();
        $currentDate = $currentDateTime->format('Y-m-d H:i:s.v'); // Current timestamp
        $db->insert(
            'users_audit',
            [
                'user_id' => $_SESSION['auth_user_id'],
                'user_event' => 'user.logout.everywhere',
                'user_resource' => 'control.panel',
                'user_agent' => $_SERVER['HTTP_USER_AGENT'],
                'user_ip' => get_client_ip(),
                'user_location' => get_client_location(),
                'event_time' => $currentDate,
                'user_data' => json_encode([
                    'remaining_session_id' => session_id(),
                    'logged_out_sessions' => 'All other sessions terminated',
                    'previous_ip' => $_SESSION['previous_ip'] ?? null,
                    'previous_user_agent' => $_SESSION['previous_user_agent'] ?? null,
                    'timestamp' => $currentDate,
                ])
            ]
        );

        Auth::logoutEverywhereElse();
    }

    public function tokenWell(Request $request, Response $response)
    {
        global $container;
        $csrf = $container->get('csrf');

        // Get CSRF token name and value
        $csrfTokenName = $csrf->getTokenName();
        $csrfTokenValue = $csrf->getTokenValue();

        // Check if tokens exist
        if (!$csrfTokenName || !$csrfTokenValue) {
            $errorResponse = json_encode(['error' => 'CSRF tokens not found']);
            $response->getBody()->write($errorResponse);
            return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
        }

        // Create JSON response in the expected format
        $csrfResponse = json_encode([
            $csrfTokenName => $csrfTokenValue
        ]);

        // Write response body and return with JSON header
        $response->getBody()->write($csrfResponse);
        return $response->withHeader('Content-Type', 'application/json')->withStatus(200);
    }

}