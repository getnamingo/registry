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

use App\Models\Contact;
use App\Lib\Mail;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;
use League\ISO3166\ISO3166;
use Egulias\EmailValidator\EmailValidator;
use Egulias\EmailValidator\Validation\DNSCheckValidation;
use Egulias\EmailValidator\Validation\MultipleValidationWithAnd;
use Egulias\EmailValidator\Validation\RFCValidation;
use Brick\Postcode\PostcodeFormatter;

class ContactsController extends Controller
{
    public function listContacts(Request $request, Response $response)
    {
        if (envi('MINIMUM_DATA') === 'true') {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }
        
        return view($response,'admin/contacts/listContacts.twig');
    }

    public function createContact(Request $request, Response $response)
    {
        if (envi('MINIMUM_DATA') === 'true') {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }

        if ($request->getMethod() === 'POST') {
            // Retrieve POST data
            $data = $request->getParsedBody();
            $db = $this->container->get('db');
            $secureAuthInfoTransfer = isSecureAuthInfoTransferEnabled($db);
            $iso3166 = new ISO3166();
            $countries = $iso3166->all();
            $contactID = $data['contactid'] ?? null;
            $registrar_id = $data['registrar'] ?? null;
            $registrars = $db->select("SELECT id, clid, name FROM registrar");
            if ($_SESSION["auth_roles"] != 0) {
                $registrar = true;
            } else {
                $registrar = null;
            }
            
            $postalInfoIntName = $data['intName'] ?? null;
            $postalInfoIntOrg = $data['org'] ?? null;
            $postalInfoIntStreet1 = $data['street1'] ?? null;
            $postalInfoIntStreet2 = $data['street2'] ?? null;
            $postalInfoIntStreet3 = $data['street3'] ?? null;
            $postalInfoIntCity = $data['city'] ?? null;
            $postalInfoIntSp = $data['sp'] ?? null;
            $postalInfoIntPc = $data['pc'] ?? null;
            $postalInfoIntCc = $data['cc'] ?? null;
            
            $postalInfoLocName = $data['locName'] ?? null;
            $postalInfoLocOrg = $data['locOrg'] ?? null;
            $postalInfoLocStreet1 = $data['locStreet1'] ?? null;
            $postalInfoLocStreet2 = $data['locStreet2'] ?? null;
            $postalInfoLocStreet3 = $data['locStreet3'] ?? null;
            $postalInfoLocCity = $data['locCity'] ?? null;
            $postalInfoLocSp = $data['locSP'] ?? null;
            $postalInfoLocPc = $data['locPC'] ?? null;
            $postalInfoLocCc = $data['locCC'] ?? null;
            
            $voice = $data['voice'] ?? null;
            $fax = $data['fax'] ?? null;
            $email = strtolower($data['email']) ?? null;
            $authInfo_pw = isset($data['authInfo']) && is_string($data['authInfo']) ? $data['authInfo'] : null;
            if ($secureAuthInfoTransfer && $authInfo_pw === null) {
                $authInfo_pw = '';
            }

            if (!$contactID) {
                $this->container->get('flash')->addMessage('error', 'Unable to create contact: Please provide a contact ID');
                return $response->withHeader('Location', '/contact/create')->withStatus(302);
            }

            // Validation for contact ID
            $invalid_identifier = validate_identifier($contactID);
            if ($invalid_identifier) {
                $this->container->get('flash')->addMessage('error', 'Unable to create contact: ' . $invalid_identifier);
                return $response->withHeader('Location', '/contact/create')->withStatus(302);
            }
            
            $contact = $db->select('SELECT * FROM contact WHERE identifier = ?', [$contactID]);
            if ($contact) {
                $this->container->get('flash')->addMessage('error', 'Unable to create contact: Contact ID already exists');
                return $response->withHeader('Location', '/contact/create')->withStatus(302);
            }

            $result = $db->selectRow('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);

            if ($_SESSION["auth_roles"] != 0) {
                $clid = $result['registrar_id'];
            } else {
                $clid = $registrar_id;
            }

            if ($postalInfoIntName) {
                if (!$postalInfoIntName) {
                    $this->container->get('flash')->addMessage('error', 'Unable to create contact: Missing contact name');
                    return $response->withHeader('Location', '/contact/create')->withStatus(302);
                }

                if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntName) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntName)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid contact name');
                    return $response->withHeader('Location', '/contact/create')->withStatus(302);
                }

                if ($postalInfoIntOrg) {
                    if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntOrg) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntOrg)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid contact org');
                        return $response->withHeader('Location', '/contact/create')->withStatus(302);
                    }
                }

                if ($postalInfoIntStreet1) {
                    if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntStreet1) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntStreet1)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid contact street');
                        return $response->withHeader('Location', '/contact/create')->withStatus(302);
                    }
                }

                if ($postalInfoIntStreet2) {
                    if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntStreet2) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntStreet2)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid contact street 2');
                        return $response->withHeader('Location', '/contact/create')->withStatus(302);
                    }
                }

                if ($postalInfoIntStreet3) {
                    if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntStreet3) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntStreet3)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid contact street 3');
                        return $response->withHeader('Location', '/contact/create')->withStatus(302);
                    }
                }

                if (preg_match('/(^\-)|(^\.)|(\-\-)|(\.\.)|(\.\-)|(\-\.)|(\-$)|(\.$)/', $postalInfoIntCity) || !preg_match('/^[a-z][a-z\-\.\'\s]{2,}$/i', $postalInfoIntCity)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid contact city');
                    return $response->withHeader('Location', '/contact/create')->withStatus(302);
                }

                if ($postalInfoIntSp) {
                    if (preg_match('/(^\-)|(^\.)|(\-\-)|(\.\.)|(\.\-)|(\-\.)|(\-$)|(\.$)/', $postalInfoIntSp) || !preg_match('/^[A-Z][a-zA-Z\-\.\s]{1,}$/', $postalInfoIntSp)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid contact state/province');
                        return $response->withHeader('Location', '/contact/create')->withStatus(302);
                    }
                }

                if ($postalInfoIntPc) {
                    if (preg_match('/(^\-)|(\-\-)|(\-$)/', $postalInfoIntPc) || !preg_match('/^[A-Z0-9\-\s]{3,}$/', $postalInfoIntPc)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid contact postal code');
                        return $response->withHeader('Location', '/contact/create')->withStatus(302);
                    }
                }

            }

            if ($postalInfoLocName) {
                if (!validateLocField($postalInfoLocName, 3)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid loc contact name');
                    return $response->withHeader('Location', '/contact/create')->withStatus(302);
                }

                if ($postalInfoLocOrg) {
                    if (!validateLocField($postalInfoLocOrg, 3)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid loc contact org');
                        return $response->withHeader('Location', '/contact/create')->withStatus(302);
                    }
                }

                if ($postalInfoLocStreet1) {
                    if (!validateLocField($postalInfoLocStreet1, 3)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid loc contact street');
                        return $response->withHeader('Location', '/contact/create')->withStatus(302);
                    }
                }

                if ($postalInfoLocStreet2) {
                    if (!validateLocField($postalInfoLocStreet2, 3)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid loc contact street 2');
                        return $response->withHeader('Location', '/contact/create')->withStatus(302);
                    }
                }

                if ($postalInfoLocStreet3) {
                    if (!validateLocField($postalInfoLocStreet3, 3)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid loc contact street 3');
                        return $response->withHeader('Location', '/contact/create')->withStatus(302);
                    }
                }

                if (!validateLocField($postalInfoLocCity, 3)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid loc contact city');
                    return $response->withHeader('Location', '/contact/create')->withStatus(302);
                }

                if ($postalInfoLocSp) {
                    if (!validateLocField($postalInfoLocSp, 2)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid loc contact state/province');
                        return $response->withHeader('Location', '/contact/create')->withStatus(302);
                    }
                }

                if ($postalInfoLocPc) {
                    if (!validateLocField($postalInfoLocPc, 3)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to create contact: Invalid loc contact postal code');
                        return $response->withHeader('Location', '/contact/create')->withStatus(302);
                    }
                }
            }

            $normalizedVoice = normalizePhoneNumber($voice, strtoupper($postalInfoIntCc));
            if (isset($normalizedVoice['error'])) {
                $this->container->get('flash')->addMessage('error', 'Unable to create contact: ' . $normalizedVoice['error']);
                return $response->withHeader('Location', '/contact/create')->withStatus(302);
            }
            $voice = $normalizedVoice['success'];

            // Validate length of $voice
            if (strlen($voice) > 17) {
                $this->container->get('flash')->addMessage('error', 'Unable to create contact: Phone number exceeds 17 characters');
                return $response->withHeader('Location', '/contact/create')->withStatus(302);
            }

            if (!empty($fax)) {
                $normalizedFax = normalizePhoneNumber($fax, strtoupper($postalInfoIntCc));
                if (isset($normalizedFax['error'])) {
                    $this->container->get('flash')->addMessage('error', 'Unable to create contact: ' . $normalizedFax['error']);
                    return $response->withHeader('Location', '/contact/create')->withStatus(302);
                }
                // Update the fax number only if normalization was successful.
                $fax = $normalizedFax['success'];
            }

            if (!validateUniversalEmail($email)) {
                $this->container->get('flash')->addMessage('error', 'Unable to create contact: Email address failed check');
                return $response->withHeader('Location', '/contact/create')->withStatus(302);
            }

            if (!$secureAuthInfoTransfer) {
                if (!$authInfo_pw) {
                    $this->container->get('flash')->addMessage('error', 'Unable to create contact: Contact authinfo missing');
                    return $response->withHeader('Location', '/contact/create')->withStatus(302);
                }

                if ((strlen($authInfo_pw) < 6) || (strlen($authInfo_pw) > 64)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to create contact: Password needs to be at least 6 and up to 64 characters long');
                    return $response->withHeader('Location', '/contact/create')->withStatus(302);
                }

                if (!preg_match('/[A-Z]/', $authInfo_pw)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to create contact: Password should have both upper and lower case characters');
                    return $response->withHeader('Location', '/contact/create')->withStatus(302);
                }
            } elseif ($authInfo_pw !== '' && !isSecureAuthInfo($authInfo_pw)) {
                $this->container->get('flash')->addMessage('error', 'Unable to create contact: Non-empty authInfo must be 20 to 64 printable ASCII characters (25 if alphanumeric only)');
                return $response->withHeader('Location', '/contact/create')->withStatus(302);
            }

            $disclose_voice = isset($data['disclose_voice']) ? 1 : 0;
            $disclose_fax = isset($data['disclose_fax']) ? 1 : 0;
            $disclose_email = isset($data['disclose_email']) ? 1 : 0;
            $disclose_name_int = isset($data['disclose_name_int']) ? 1 : 0;
            $disclose_name_loc = isset($data['disclose_name_loc']) ? 1 : 0;
            $disclose_org_int = isset($data['disclose_org_int']) ? 1 : 0;
            $disclose_org_loc = isset($data['disclose_org_loc']) ? 1 : 0;
            $disclose_addr_int = isset($data['disclose_addr_int']) ? 1 : 0;
            $disclose_addr_loc = isset($data['disclose_addr_loc']) ? 1 : 0;

            if ($data['nin']) {
                $nin = $data['nin'];
                $nin_type = (isset($data['isBusiness']) && $data['isBusiness'] === 'on') ? 'business' : 'personal';

                if (!preg_match('/\d/', $nin)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to create contact: NIN should contain one or more numbers');
                    return $response->withHeader('Location', '/contact/create')->withStatus(302);
                }
            }
            
            // Check if either postalInfoIntName or postalInfoLocName exists
            if (!$postalInfoIntName && !$postalInfoLocName) {
                $this->container->get('flash')->addMessage('error', 'Unable to create contact: At least one of the postal info types (INT or LOC) is required.');
                return $response->withHeader('Location', '/contact/create')->withStatus(302);
            }
            
            try {
                $db->beginTransaction();
                $currentDateTime = new \DateTime();
                $crdate = $currentDateTime->format('Y-m-d H:i:s.v');
                $db->insert(
                    'contact',
                    [
                        'identifier' => $contactID,
                        'voice' => $voice,
                        'voice_x' => null,
                        'fax' => $fax ?? null,
                        'fax_x' => null,
                        'email' => $email,
                        'nin' => $nin ?? null,
                        'nin_type' => $nin_type ?? null,
                        'clid' => $clid,
                        'crid' => $clid,
                        'crdate' => $crdate,
                        'disclose_voice' => $disclose_voice,
                        'disclose_fax' => $disclose_fax,
                        'disclose_email' => $disclose_email
                    ]
                );
                $contact_id = $db->getLastInsertId(envi('DB_DRIVER') === 'pgsql' ? 'contact_id_seq' : null);
                
                if ($postalInfoIntName) {
                    $db->insert(
                        envi('DB_DRIVER') === 'pgsql' ? 'contact_postalinfo' : 'contact_postalInfo',
                        [
                            'contact_id' => $contact_id,
                            'type' => 'int',
                            'name' => $postalInfoIntName ?? null,
                            'org' => $postalInfoIntOrg ?? null,
                            'street1' => $postalInfoIntStreet1 ?? null,
                            'street2' => $postalInfoIntStreet2 ?? null,
                            'street3' => $postalInfoIntStreet3 ?? null,
                            'city' => $postalInfoIntCity ?? null,
                            'sp' => $postalInfoIntSp ?? null,
                            'pc' => $postalInfoIntPc ?? null,
                            'cc' => $postalInfoIntCc ?? null,
                            'disclose_name_int' => $disclose_name_int,
                            'disclose_org_int' => $disclose_org_int,
                            'disclose_addr_int' => $disclose_addr_int
                        ]
                    );
                }

                if ($postalInfoLocName) {
                    $db->insert(
                        envi('DB_DRIVER') === 'pgsql' ? 'contact_postalinfo' : 'contact_postalInfo',
                        [
                            'contact_id' => $contact_id,
                            'type' => 'loc',
                            'name' => $postalInfoLocName ?? null,
                            'org' => $postalInfoLocOrg ?? null,
                            'street1' => $postalInfoLocStreet1 ?? null,
                            'street2' => $postalInfoLocStreet2 ?? null,
                            'street3' => $postalInfoLocStreet3 ?? null,
                            'city' => $postalInfoLocCity ?? null,
                            'sp' => $postalInfoLocSp ?? null,
                            'pc' => $postalInfoLocPc ?? null,
                            'cc' => $postalInfoLocCc ?? null,
                            'disclose_name_loc' => $disclose_name_loc,
                            'disclose_org_loc' => $disclose_org_loc,
                            'disclose_addr_loc' => $disclose_addr_loc
                        ]
                    );
                }

                if ($secureAuthInfoTransfer) {
                    storeAuthInfo($db, 'contact', (int)$contact_id, $authInfo_pw);
                } else {
                    $db->insert(
                        envi('DB_DRIVER') === 'pgsql' ? 'contact_authinfo' : 'contact_authInfo',
                        [
                            'contact_id' => $contact_id,
                            'authtype' => 'pw',
                            'authinfo' => $authInfo_pw
                        ]
                    );
                }

                $db->insert(
                    'contact_status',
                    [
                        'contact_id' => $contact_id,
                        'status' => 'ok'
                    ]
                );

                $db->commit();
            } catch (Exception $e) {
                $db->rollBack();
                $this->container->get('flash')->addMessage('error', 'Database failure: ' . $e->getMessage());
                return $response->withHeader('Location', '/contact/create')->withStatus(302);
            }
            
            $crdate = $db->selectValue(
                "SELECT crdate FROM contact WHERE id = ? LIMIT 1",
                [$contact_id]
            );
            
            $this->container->get('flash')->addMessage('success', 'Contact ' . $contactID . ' has been created successfully on ' . $crdate);
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }

        $iso3166 = new ISO3166();
        $db = $this->container->get('db');
        $countries = $iso3166->all();
        $registrars = $db->select("SELECT id, clid, name FROM registrar");
        if ($_SESSION["auth_roles"] != 0) {
            $registrar = true;
        } else {
            $registrar = null;
        }
        
        // Default view for GET requests or if POST data is not set
        return view($response,'admin/contacts/createContact.twig', [
            'registrars' => $registrars,
            'countries' => $countries,
            'registrar' => $registrar,
            'secureAuthInfoTransfer' => isSecureAuthInfoTransferEnabled($db),
        ]);
    }
    
    public function createContactApi(Request $request, Response $response)
    {
        if (envi('MINIMUM_DATA') === 'true') {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }

        if ($request->getMethod() === 'POST') {
            // Retrieve POST data
            $data = $request->getParsedBody();
            $db = $this->container->get('db');
            $secureAuthInfoTransfer = isSecureAuthInfoTransferEnabled($db);
            $iso3166 = new ISO3166();
            $countries = $iso3166->all();
            $contactID = $data['contactid'] ?? null;
            $registrar_id = $data['registrar'] ?? null;
            $registrars = $db->select("SELECT id, clid, name FROM registrar");
            if ($_SESSION["auth_roles"] != 0) {
                $registrar = true;
            } else {
                $registrar = null;
            }
            
            $postalInfoIntName = $data['intName'] ?? null;
            $postalInfoIntOrg = $data['org'] ?? null;
            $postalInfoIntStreet1 = $data['street1'] ?? null;
            $postalInfoIntStreet2 = $data['street2'] ?? null;
            $postalInfoIntStreet3 = $data['street3'] ?? null;
            $postalInfoIntCity = $data['city'] ?? null;
            $postalInfoIntSp = $data['sp'] ?? null;
            $postalInfoIntPc = $data['pc'] ?? null;
            $postalInfoIntCc = $data['cc'] ?? null;
            
            $postalInfoLocName = $data['locName'] ?? null;
            $postalInfoLocOrg = $data['locOrg'] ?? null;
            $postalInfoLocStreet1 = $data['locStreet1'] ?? null;
            $postalInfoLocStreet2 = $data['locStreet2'] ?? null;
            $postalInfoLocStreet3 = $data['locStreet3'] ?? null;
            $postalInfoLocCity = $data['locCity'] ?? null;
            $postalInfoLocSp = $data['locSP'] ?? null;
            $postalInfoLocPc = $data['locPC'] ?? null;
            $postalInfoLocCc = $data['locCC'] ?? null;
            
            $voice = $data['voice'] ?? null;
            $fax = $data['fax'] ?? null;
            $email = strtolower($data['email']) ?? null;
            $authInfo_pw = isset($data['authInfoc']) && is_string($data['authInfoc']) ? $data['authInfoc'] : null;
            if ($secureAuthInfoTransfer && $authInfo_pw === null) {
                $authInfo_pw = '';
            }

            if (!$contactID) {
                $error = ["error" => "Unable to create contact: Please provide a contact ID"];
                $response->getBody()->write(json_encode($error));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            // Validation for contact ID
            $invalid_identifier = validate_identifier($contactID);
            if ($invalid_identifier) {
                $error = ["error" => "Unable to create contact: " . $invalid_identifier];
                $response->getBody()->write(json_encode($error));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            
            $contact = $db->select('SELECT * FROM contact WHERE identifier = ?', [$contactID]);
            if ($contact) {
                $error = ["error" => "Unable to create contact: Contact ID already exists"];
                $response->getBody()->write(json_encode($error));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $result = $db->selectRow('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);

            if ($_SESSION["auth_roles"] != 0) {
                $clid = $result['registrar_id'];
            } else {
                $clid = $registrar_id;
            }

            if ($postalInfoIntName) {
                if (!$postalInfoIntName) {
                    $error = ["error" => "Unable to create contact: Missing contact name"];
                    $response->getBody()->write(json_encode($error));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }

                if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntName) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntName)) {
                    $error = ["error" => "Unable to create contact: Invalid contact name"];
                    $response->getBody()->write(json_encode($error));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }

                if ($postalInfoIntOrg) {
                    if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntOrg) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntOrg)) {
                        $error = ["error" => "Unable to create contact: Invalid contact org"];
                        $response->getBody()->write(json_encode($error));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }

                if ($postalInfoIntStreet1) {
                    if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntStreet1) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntStreet1)) {
                        $error = ["error" => "Unable to create contact: Invalid contact street"];
                        $response->getBody()->write(json_encode($error));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }

                if ($postalInfoIntStreet2) {
                    if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntStreet2) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntStreet2)) {
                        $error = ["error" => "Unable to create contact: Invalid contact street 2"];
                        $response->getBody()->write(json_encode($error));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }

                if ($postalInfoIntStreet3) {
                    if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntStreet3) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntStreet3)) {
                        $error = ["error" => "Unable to create contact: Invalid contact street 3"];
                        $response->getBody()->write(json_encode($error));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }

                if (preg_match('/(^\-)|(^\.)|(\-\-)|(\.\.)|(\.\-)|(\-\.)|(\-$)|(\.$)/', $postalInfoIntCity) || !preg_match('/^[a-z][a-z\-\.\'\s]{2,}$/i', $postalInfoIntCity)) {
                    $error = ["error" => "Unable to create contact: Invalid contact city"];
                    $response->getBody()->write(json_encode($error));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }

                if ($postalInfoIntSp) {
                    if (preg_match('/(^\-)|(^\.)|(\-\-)|(\.\.)|(\.\-)|(\-\.)|(\-$)|(\.$)/', $postalInfoIntSp) || !preg_match('/^[A-Z][a-zA-Z\-\.\s]{1,}$/', $postalInfoIntSp)) {
                        $error = ["error" => "Unable to create contact: Invalid contact state/province"];
                        $response->getBody()->write(json_encode($error));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }

                if ($postalInfoIntPc) {
                    if (preg_match('/(^\-)|(\-\-)|(\-$)/', $postalInfoIntPc) || !preg_match('/^[A-Z0-9\-\s]{3,}$/', $postalInfoIntPc)) {
                        $error = ["error" => "Unable to create contact: Invalid contact postal code"];
                        $response->getBody()->write(json_encode($error));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }

            }

            if ($postalInfoLocName) {
                if (!validateLocField($postalInfoLocName, 3)) {
                    $error = ["error" => "Unable to create contact: Invalid loc contact name"];
                    $response->getBody()->write(json_encode($error));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }

                if ($postalInfoLocOrg) {
                    if (!validateLocField($postalInfoLocOrg, 3)) {
                        $error = ["error" => "Unable to create contact: Invalid loc contact org"];
                        $response->getBody()->write(json_encode($error));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }

                if ($postalInfoLocStreet1) {
                    if (!validateLocField($postalInfoLocStreet1, 3)) {
                        $error = ["error" => "Unable to create contact: Invalid loc contact street"];
                        $response->getBody()->write(json_encode($error));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }

                if ($postalInfoLocStreet2) {
                    if (!validateLocField($postalInfoLocStreet2, 3)) {
                        $error = ["error" => "Unable to create contact: Invalid loc contact street 2"];
                        $response->getBody()->write(json_encode($error));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }

                if ($postalInfoLocStreet3) {
                    if (!validateLocField($postalInfoLocStreet3, 3)) {
                        $error = ["error" => "Unable to create contact: Invalid loc contact street 3"];
                        $response->getBody()->write(json_encode($error));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }

                if (!validateLocField($postalInfoLocCity, 3)) {
                    $error = ["error" => "Unable to create contact: Invalid loc contact city"];
                    $response->getBody()->write(json_encode($error));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }

                if ($postalInfoLocSp) {
                    if (!validateLocField($postalInfoLocSp, 2)) {
                        $error = ["error" => "Unable to create contact: Invalid loc contact state/province"];
                        $response->getBody()->write(json_encode($error));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }

                if ($postalInfoLocPc) {
                    if (!validateLocField($postalInfoLocPc, 3)) {
                        $error = ["error" => "Unable to create contact: Invalid loc contact postal code"];
                        $response->getBody()->write(json_encode($error));
                        return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                    }
                }
            }

            $normalizedVoice = normalizePhoneNumber($voice, strtoupper($postalInfoIntCc));
            if (isset($normalizedVoice['error'])) {
                $error = ["error" => "Unable to create contact: " . $normalizedVoice['error']];
                $response->getBody()->write(json_encode($error));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            $voice = $normalizedVoice['success'];

            // Validate length of $voice
            if (strlen($voice) > 17) {
                $error = ["error" => "Unable to create contact: Phone number exceeds 17 characters"];
                $response->getBody()->write(json_encode($error));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            if (!empty($fax)) {
                $normalizedFax = normalizePhoneNumber($fax, strtoupper($postalInfoIntCc));
                if (isset($normalizedFax['error'])) {
                    $error = ["error" => "Unable to create contact: " . $normalizedFax['error']];
                    $response->getBody()->write(json_encode($error));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }
                // Update the fax number only if normalization was successful.
                $fax = $normalizedFax['success'];
            }

            if (!validateUniversalEmail($email)) {
                $error = ["error" => "Unable to create contact: Email address failed check"];
                $response->getBody()->write(json_encode($error));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            
            if (!$secureAuthInfoTransfer) {
                if (!$authInfo_pw) {
                    $error = ["error" => "Unable to create contact: Contact authinfo missing"];
                    $response->getBody()->write(json_encode($error));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }

                if ((strlen($authInfo_pw) < 6) || (strlen($authInfo_pw) > 64)) {
                    $error = ["error" => "Unable to create contact: Password needs to be at least 6 and up to 64 characters long"];
                    $response->getBody()->write(json_encode($error));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }

                if (!preg_match('/[A-Z]/', $authInfo_pw)) {
                    $error = ["error" => "Unable to create contact: Password should have both upper and lower case characters"];
                    $response->getBody()->write(json_encode($error));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }
            } elseif ($authInfo_pw !== '' && !isSecureAuthInfo($authInfo_pw)) {
                $error = ["error" => "Unable to create contact: Non-empty authInfo must be 20 to 64 printable ASCII characters (25 if alphanumeric only)"];
                $response->getBody()->write(json_encode($error));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }

            $disclose_voice = isset($data['disclose_voice']) ? 1 : 0;
            $disclose_fax = isset($data['disclose_fax']) ? 1 : 0;
            $disclose_email = isset($data['disclose_email']) ? 1 : 0;
            $disclose_name_int = isset($data['disclose_name_int']) ? 1 : 0;
            $disclose_name_loc = isset($data['disclose_name_loc']) ? 1 : 0;
            $disclose_org_int = isset($data['disclose_org_int']) ? 1 : 0;
            $disclose_org_loc = isset($data['disclose_org_loc']) ? 1 : 0;
            $disclose_addr_int = isset($data['disclose_addr_int']) ? 1 : 0;
            $disclose_addr_loc = isset($data['disclose_addr_loc']) ? 1 : 0;

            if ($data['nin']) {
                $nin = $data['nin'];
                $nin_type = (isset($data['isBusiness']) && $data['isBusiness'] === 'on') ? 'business' : 'personal';

                if (!preg_match('/\d/', $nin)) {
                    $error = ["error" => "Unable to create contact: NIN should contain one or more numbers"];
                    $response->getBody()->write(json_encode($error));
                    return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
                }
            }
            
            // Check if either postalInfoIntName or postalInfoLocName exists
            if (!$postalInfoIntName && !$postalInfoLocName) {
                $error = ["error" => "Unable to create contact: At least one of the postal info types (INT or LOC) is required"];
                $response->getBody()->write(json_encode($error));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(400);
            }
            
            try {
                $db->beginTransaction();
                $currentDateTime = new \DateTime();
                $crdate = $currentDateTime->format('Y-m-d H:i:s.v');
                $db->insert(
                    'contact',
                    [
                        'identifier' => $contactID,
                        'voice' => $voice,
                        'voice_x' => null,
                        'fax' => $fax ?? null,
                        'fax_x' => null,
                        'email' => $email,
                        'nin' => $nin ?? null,
                        'nin_type' => $nin_type ?? null,
                        'clid' => $clid,
                        'crid' => $clid,
                        'crdate' => $crdate,
                        'disclose_voice' => $disclose_voice,
                        'disclose_fax' => $disclose_fax,
                        'disclose_email' => $disclose_email
                    ]
                );
                $contact_id = $db->getLastInsertId(envi('DB_DRIVER') === 'pgsql' ? 'contact_id_seq' : null);
                
                if ($postalInfoIntName) {
                    $db->insert(
                        envi('DB_DRIVER') === 'pgsql' ? 'contact_postalinfo' : 'contact_postalInfo',
                        [
                            'contact_id' => $contact_id,
                            'type' => 'int',
                            'name' => $postalInfoIntName ?? null,
                            'org' => $postalInfoIntOrg ?? null,
                            'street1' => $postalInfoIntStreet1 ?? null,
                            'street2' => $postalInfoIntStreet2 ?? null,
                            'street3' => $postalInfoIntStreet3 ?? null,
                            'city' => $postalInfoIntCity ?? null,
                            'sp' => $postalInfoIntSp ?? null,
                            'pc' => $postalInfoIntPc ?? null,
                            'cc' => $postalInfoIntCc ?? null,
                            'disclose_name_int' => $disclose_name_int,
                            'disclose_org_int' => $disclose_org_int,
                            'disclose_addr_int' => $disclose_addr_int
                        ]
                    );
                }

                if ($postalInfoLocName) {
                    $db->insert(
                        envi('DB_DRIVER') === 'pgsql' ? 'contact_postalinfo' : 'contact_postalInfo',
                        [
                            'contact_id' => $contact_id,
                            'type' => 'loc',
                            'name' => $postalInfoLocName ?? null,
                            'org' => $postalInfoLocOrg ?? null,
                            'street1' => $postalInfoLocStreet1 ?? null,
                            'street2' => $postalInfoLocStreet2 ?? null,
                            'street3' => $postalInfoLocStreet3 ?? null,
                            'city' => $postalInfoLocCity ?? null,
                            'sp' => $postalInfoLocSp ?? null,
                            'pc' => $postalInfoLocPc ?? null,
                            'cc' => $postalInfoLocCc ?? null,
                            'disclose_name_loc' => $disclose_name_loc,
                            'disclose_org_loc' => $disclose_org_loc,
                            'disclose_addr_loc' => $disclose_addr_loc
                        ]
                    );
                }
                
                if ($secureAuthInfoTransfer) {
                    storeAuthInfo($db, 'contact', (int)$contact_id, $authInfo_pw);
                } else {
                    $db->insert(
                        envi('DB_DRIVER') === 'pgsql' ? 'contact_authinfo' : 'contact_authInfo',
                        [
                            'contact_id' => $contact_id,
                            'authtype' => 'pw',
                            'authinfo' => $authInfo_pw
                        ]
                    );
                }

                $db->insert(
                    'contact_status',
                    [
                        'contact_id' => $contact_id,
                        'status' => 'ok'
                    ]
                );

                $db->commit();
            } catch (Exception $e) {
                $db->rollBack();
                $error = ["error" => 'Database failure: ' . $e->getMessage()];
                $response->getBody()->write(json_encode($error));
                return $response->withHeader('Content-Type', 'application/json')->withStatus(500);
            }
            
            $crdate = $db->selectValue(
                "SELECT crdate FROM contact WHERE id = ? LIMIT 1",
                [$contact_id]
            );

            // Return JSON response
            $data = [
                "identifier" => $contactID,
                "email" => $email,
                "phone" => $voice,
                "crdate" => $crdate
            ];

            $response->getBody()->write(json_encode($data));
            return $response->withHeader('Content-Type', 'application/json')->withStatus(201);
        }

        return $response->withHeader('Location', '/contacts')->withStatus(302);
    }

    public function viewContact(Request $request, Response $response, $args) 
    {
        if (envi('MINIMUM_DATA') === 'true') {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }
        
        $db = $this->container->get('db');
        // Get the current URI
        $uri = $request->getUri()->getPath();

        if ($args) {
            $args = trim($args);

            if (!preg_match('/^[a-zA-Z0-9\-]+$/', $args)) {
                $this->container->get('flash')->addMessage('error', 'Invalid contact ID format');
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }
        
            $contact = $db->selectRow('SELECT id, identifier, voice, fax, email, nin, nin_type, crdate, lastupdate, clid, disclose_voice, disclose_fax, disclose_email FROM contact WHERE identifier = ?',
            [ $args ]);

            if ($contact) {
                $registrars = $db->selectRow('SELECT id, clid, name FROM registrar WHERE id = ?', [$contact['clid']]);
                $iso3166 = new ISO3166();
                $countries = $iso3166->all();

                // Check if the user is not an admin (assuming role 0 is admin)
                if ($_SESSION["auth_roles"] != 0) {
                    $userRegistrars = $db->select('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);

                    // Assuming $userRegistrars returns an array of arrays, each containing 'registrar_id'
                    $userRegistrarIds = array_column($userRegistrars, 'registrar_id');

                    // Check if the registrar's ID is in the user's list of registrar IDs
                    if (!in_array($registrars['id'], $userRegistrarIds)) {
                        // Redirect to the contacts view if the user is not authorized for this contact
                        return $response->withHeader('Location', '/contacts')->withStatus(302);
                    }
                }
                
                $contactStatus = $db->selectRow('SELECT status FROM contact_status WHERE contact_id = ?',
                [ $contact['id'] ]);
                $secureAuthInfoTransfer = isSecureAuthInfoTransferEnabled($db);
                $contactAuth = $secureAuthInfoTransfer ? null : $db->selectRow('SELECT authinfo FROM contact_authInfo WHERE contact_id = ?',
                [ $contact['id'] ]);
                $contactLinked = $db->selectRow('SELECT domain_id, type FROM domain_contact_map WHERE contact_id = ?',
                [ $contact['id'] ]);
                $contactPostal = $db->select('SELECT * FROM contact_postalInfo WHERE contact_id = ?',
                [ $contact['id'] ]);
                
                $responseData = [
                    'contact' => $contact,
                    'contactStatus' => $contactStatus,
                    'contactLinked' => $contactLinked,
                    'contactAuth' => $contactAuth,
                    'contactPostal' => $contactPostal,
                    'registrars' => $registrars,
                    'currentUri' => $uri,
                    'countries' => $countries
                ];
                
                $verifyPhone = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyPhone'");
                $verifyEmail = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyEmail'");
                $verifyPostal = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyPostal'");
        
                if ($verifyPhone == 'on' || $verifyEmail == 'on' || $verifyPostal == 'on') {
                    $contact_validation = $db->selectRow('SELECT validation, validation_stamp, validation_log FROM contact WHERE identifier = ?', [ $args ]);
                    $responseData['contact_valid'] = $contact_validation['validation'];
                    $responseData['validation_enabled'] = true;
                }

                return view($response, 'admin/contacts/viewContact.twig', $responseData);
            } else {
                // Contact does not exist, redirect to the contacts view
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }
        } else {
            // Redirect to the contacts view
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }
    }

    public function historyContact(Request $request, Response $response, $args) 
    {
        if (envi('MINIMUM_DATA') === 'true') {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        $db = $this->container->get('db');
        $db_audit = $this->container->get('db_audit');
        // Get the current URI
        $uri = $request->getUri()->getPath();

        if ($args) {
            $args = trim($args);

            if (!preg_match('/^[a-zA-Z0-9\-]+$/', $args)) {
                $this->container->get('flash')->addMessage('error', 'Invalid contact ID format');
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }

            $auditSchema = envi('DB_DRIVER') === 'pgsql' ? "'public'" : 'DATABASE()';
            $auditEnabled = (int) $db_audit->selectValue(
                "SELECT COUNT(*)
                 FROM information_schema.tables
                 WHERE table_schema = $auditSchema
                   AND table_name = 'domain'"
            ) > 0;

            if (!$auditEnabled) {
                $this->container->get('flash')->addMessage(
                    'error',
                    'Audit database is not configured. See the documentation to enable it.'
                );

                return $response
                    ->withHeader('Location', '/contact/view/'.$args)
                    ->withStatus(302);
            }

            try {
                $exists = $db_audit->selectValue('SELECT 1 FROM domain LIMIT 1');
            } catch (\PDOException $e) {
                throw new \RuntimeException('Audit table is empty or not configured');
            }

            $contact = $db->selectRow('SELECT id, identifier, clid FROM contact WHERE identifier = ?',
            [ $args ]);

            if ($contact) {
                $registrars = $db->selectRow('SELECT id, clid, name FROM registrar WHERE id = ?', [$contact['clid']]);

                // Check if the user is not an admin (assuming role 0 is admin)
                if ($_SESSION["auth_roles"] != 0) {
                    $userRegistrars = $db->select('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);

                    // Assuming $userRegistrars returns an array of arrays, each containing 'registrar_id'
                    $userRegistrarIds = array_column($userRegistrars, 'registrar_id');

                    // Check if the registrar's ID is in the user's list of registrar IDs
                    if (!in_array($registrars['id'], $userRegistrarIds)) {
                        // Redirect to the contacts view if the user is not authorized for this contact
                        return $response->withHeader('Location', '/contacts')->withStatus(302);
                    }
                }

                $history_contact = $db_audit->select(
                    'SELECT * FROM contact WHERE identifier = ?', [$args]
                );
                $history_postal = $db_audit->select(
                    'SELECT * FROM contact_postalInfo WHERE id = ?', [$contact['id']]
                );

                $history = array_merge((array)$history_contact, (array)$history_postal);
                usort($history, fn($a, $b) => strcmp($b['audit_timestamp'], $a['audit_timestamp']));
                $users = $db->select('SELECT id, username FROM users');

                $userMap = array_column($users, 'username', 'id');

                if (!empty($history)) {
                    foreach ($history as &$row) {
                        if (isset($userMap[$row['audit_usr_id']])) {
                            $row['audit_usr_id'] = $userMap[$row['audit_usr_id']];
                        }
                    }
                    unset($row);
                }

                return view($response,'admin/contacts/historyContact.twig', [
                    'contact' => $contact,
                    'history' => $history,
                    'currentUri' => $uri
                ]);
            } else {
                // Contact does not exist, redirect to the contacts view
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }

        } else {
            // Redirect to the contacts view
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }

    }
    
    public function updateContact(Request $request, Response $response, $args) 
    {
        if (envi('MINIMUM_DATA') === 'true') {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }

        $db = $this->container->get('db');
        // Get the current URI
        $uri = $request->getUri()->getPath();

        if ($args) {
            $args = trim($args);

            if (!preg_match('/^[a-zA-Z0-9\-]+$/', $args)) {
                $this->container->get('flash')->addMessage('error', 'Invalid contact ID format');
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }
            
            $contact = $db->selectRow('SELECT id, identifier, voice, fax, email, nin, nin_type, crdate, clid, disclose_voice, disclose_fax, disclose_email FROM contact WHERE identifier = ?',
            [ $args ]);

            if ($contact) {
                $registrars = $db->selectRow('SELECT id, clid, name FROM registrar WHERE id = ?', [$contact['clid']]);
                $iso3166 = new ISO3166();
                $countries = $iso3166->all();

                // Check if the user is not an admin (assuming role 0 is admin)
                if ($_SESSION["auth_roles"] != 0) {
                    $userRegistrars = $db->select('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);

                    // Assuming $userRegistrars returns an array of arrays, each containing 'registrar_id'
                    $userRegistrarIds = array_column($userRegistrars, 'registrar_id');

                    // Check if the registrar's ID is in the user's list of registrar IDs
                    if (!in_array($registrars['id'], $userRegistrarIds)) {
                        // Redirect to the contacts view if the user is not authorized for this contact
                        return $response->withHeader('Location', '/contacts')->withStatus(302);
                    }
                }
                
                $contactStatus = $db->selectRow('SELECT status FROM contact_status WHERE contact_id = ?',
                [ $contact['id'] ]);
                $secureAuthInfoTransfer = isSecureAuthInfoTransferEnabled($db);
                $contactAuth = $secureAuthInfoTransfer ? null : $db->selectRow('SELECT authinfo FROM contact_authInfo WHERE contact_id = ?',
                [ $contact['id'] ]);
                $contactPostal = $db->select('SELECT * FROM contact_postalInfo WHERE contact_id = ?',
                [ $contact['id'] ]);

                $_SESSION['contacts_to_update'] = [$contact['identifier']];

                $responseData = [
                    'contact' => $contact,
                    'contactStatus' => $contactStatus,
                    'contactAuth' => $contactAuth,
                    'contactPostal' => $contactPostal,
                    'registrars' => $registrars,
                    'countries' => $countries,
                    'currentUri' => $uri,
                    'secureAuthInfoTransfer' => $secureAuthInfoTransfer
                ];
                
                $verifyPhone = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyPhone'");
                $verifyEmail = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyEmail'");
                $verifyPostal = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyPostal'");
        
                if ($verifyPhone == 'on' || $verifyEmail == 'on' || $verifyPostal == 'on') {
                    $contact_validation = $db->selectRow('SELECT validation, validation_stamp, validation_log FROM contact WHERE identifier = ?', [ $args ]);
                    $responseData['contact_valid'] = $contact_validation['validation'];
                    $responseData['validation_enabled'] = true;
                }

                return view($response, 'admin/contacts/updateContact.twig', $responseData);
            } else {
                // Contact does not exist, redirect to the contacts view
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }

        } else {
            // Redirect to the contacts view
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }

    }
    
    public function validateContact(Request $request, Response $response, $args) 
    {
        if (envi('MINIMUM_DATA') === 'true') {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }

        $db = $this->container->get('db');
        $identifier = trim((string) $args);
        $redirectUrl = '/contact/validate/' . rawurlencode($identifier);
        $verifyPhone = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyPhone'");
        $verifyEmail = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyEmail'");
        $verifyPostal = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyPostal'");
                
        if ($verifyPhone === NULL && $verifyEmail === NULL && $verifyPostal === NULL) {
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }
    
        if ($identifier === '' || !preg_match('/^[a-zA-Z0-9\-]+$/', $identifier)) {
            $this->container->get('flash')->addMessage('error',    'Invalid contact ID format');
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }
   
        $contact = $db->selectRow('SELECT id, identifier, voice, fax, email, nin, nin_type, crdate, clid, disclose_voice, disclose_fax, disclose_email, validation, validation_stamp, validation_log FROM contact WHERE identifier = ?', [ $args ]);
            
        if ($_SESSION["auth_roles"] != 0) {
            $clid = $db->selectValue('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);
            $contact_clid = $contact['clid'];
            if ($contact_clid != $clid) {
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }
        } else {
            $clid = $contact['clid'];
        }
        
        if (!$contact) {
            $this->container->get('flash')->addMessage('error', 'Contact not found');
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }

        $registrars = $db->selectRow('SELECT id, clid, name FROM registrar WHERE id = ?', [$contact['clid']]);
        $iso3166 = new ISO3166();
        $countries = $iso3166->all();

        $contactStatus = $db->selectRow('SELECT status FROM contact_status WHERE contact_id = ?', [ $contact['id'] ]);
        $contactAuth = isSecureAuthInfoTransferEnabled($db)
            ? null
            : $db->selectRow('SELECT authinfo FROM contact_authInfo WHERE contact_id = ?', [ $contact['id'] ]);
        $contactPostal = $db->select('SELECT * FROM contact_postalInfo WHERE contact_id = ?', [ $contact['id'] ]);

        $_SESSION['contacts_to_validate'] = [$contact['identifier']];
        
        $logLines = [];

        if (!empty($contact['validation_log'])) {
            $logLines = preg_split(
                '/\R/u',
                trim((string) $contact['validation_log'])
            ) ?: [];

            $logLines = array_values(array_filter(
                $logLines,
                static fn ($line): bool => trim((string) $line) !== ''
            ));

            /*
             * Show newest entries first without changing stored order.
             */
            $logLines = array_reverse($logLines);
        }

        $responseData = [
            'contact' => $contact,
            'contactStatus' => $contactStatus,
            'contactAuth' => $contactAuth,
            'contactPostal' => $contactPostal,
            'registrars' => $registrars,
            'countries' => $countries,
            'isValidated' => (int) $contact['validation'] > 0,
            'validationStamp' => $contact['validation_stamp'] ?? null,
            'validationLog' => $logLines,
            'currentUri' => $request->getUri()->getPath(),
        ];
                
        $verifyPhone = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyPhone'");
        $verifyEmail = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyEmail'");
        $verifyPostal = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyPostal'");
        
        if ($verifyPhone == 'on' || $verifyEmail == 'on' || $verifyPostal == 'on') {
            $contact_validation = $db->selectRow('SELECT validation, validation_stamp, validation_log FROM contact WHERE identifier = ?', [ $args ]);
            $responseData['contact_valid'] = $contact_validation['validation'];
            $responseData['validation_enabled'] = true;
            $responseData['verifyPhone'] = $verifyPhone;
            $responseData['verifyEmail'] = $verifyEmail;
            $responseData['verifyPostal'] = $verifyPostal;
        }
                
        if ($verifyPhone == 'on') {
            $phoneUtil = \libphonenumber\PhoneNumberUtil::getInstance();
            try {
                $numberProto = $phoneUtil->parse($contact['voice'], $contactPostal[0]['cc']);
                $isValid = $phoneUtil->isValidNumber($numberProto);
                $responseData['phoneDetails'] = $isValid;
            } catch (\libphonenumber\NumberParseException $e) {
                $responseData['phoneDetails'] = $e;
            }
        }
                
        if ($verifyEmail == 'on') {
            $validator = new EmailValidator();
            $multipleValidations = new MultipleValidationWithAnd([
                new RFCValidation(),
                new DNSCheckValidation()
            ]);
            $isValid = $validator->isValid($contact['email'], $multipleValidations);
            $responseData['emailDetails'] = $isValid;
        }
                
        if ($verifyPostal == 'on') {
            $formatter = new PostcodeFormatter();
            try {
                $isValid = $formatter->format($contactPostal[0]['cc'], $contactPostal[0]['pc']);
                $responseData['postalDetails'] = $isValid;
            } catch (\Brick\Postcode\UnknownCountryException $e) {
                $responseData['postalDetails'] = null;
                $responseData['postalDetailsI'] = $e;
            } catch (\Brick\Postcode\InvalidPostcodeException $e) {
                $responseData['postalDetails'] = null;
                $responseData['postalDetailsI'] = $e;
            }        
        }

		$responseData['sumsub_enabled'] = !empty(envi('SUMSUB_TOKEN')) && !empty(envi('SUMSUB_KEY'));

        return view($response, 'admin/contacts/validateContact.twig', $responseData);
    }
    
    public function approveContact(Request $request, Response $response) 
    {
        if (envi('MINIMUM_DATA') === 'true') {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }

        if ($request->getMethod() === 'POST') {
            $db = $this->container->get('db');
            $verifyPhone = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyPhone'");
            $verifyEmail = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyEmail'");
            $verifyPostal = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyPostal'");
                    
            if ($verifyPhone === NULL && $verifyEmail === NULL && $verifyPostal === NULL) {
                // Redirect to the contacts view
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }

            // Retrieve POST data
            $data = $request->getParsedBody();
            $action = trim((string) ($data['action'] ?? ''));
            $note = trim((string) ($data['note'] ?? ''));
            // Get the current URI
            $uri = $request->getUri()->getPath();

            if (!empty($_SESSION['contacts_to_validate'])) {
                $identifier = $_SESSION['contacts_to_validate'][0];
            } else {
                $this->container->get('flash')->addMessage('error', 'No contact specified for validation');
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }
            $identifier = trim((string) $identifier);
            $redirectUrl = '/contact/validate/' . rawurlencode($identifier);

            if (!in_array($action, ['validate', 'unvalidate', 'note'], true)) {
                $this->container->get('flash')->addMessage('error',    'Invalid validation action');
                return $response->withHeader('Location', $redirectUrl)->withStatus(302);
            }

            $note = preg_replace('/\s+/u', ' ', $note) ?? '';
            $note = mb_substr($note, 0, 5000);

            if ($action === 'note' && $note === '') {
                $this->container->get('flash')->addMessage('error', 'Audit note cannot be empty');
                return $response->withHeader('Location', $redirectUrl)->withStatus(302);
            }

            if (!preg_match('/^[a-zA-Z0-9\-]+$/', $identifier)) {
                $this->container->get('flash')->addMessage('error', 'Invalid contact ID format');
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }

            $contact = $db->selectRow('SELECT id, identifier, voice, fax, email, nin, nin_type, crdate, clid, disclose_voice, disclose_fax, disclose_email, validation, validation_stamp, validation_log FROM contact WHERE identifier = ?',
            [ $identifier ]);
            
            if ($_SESSION["auth_roles"] != 0) {
                $clid = $db->selectValue('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);
                $contact_clid = $contact['clid'];
                if ($contact_clid != $clid) {
                    return $response->withHeader('Location', '/contacts')->withStatus(302);
                }
            } else {
                $clid = $contact['clid'];
            }
            
            if ($contact) {
                $adminId = (int) ($_SESSION['auth_user_id'] ?? 0);
                $adminUsername = trim((string) $db->selectValue('SELECT username FROM users WHERE id = ?', [$adminId]));

                if ($adminUsername === '') {
                    $adminUsername = 'admin';
                }

                $adminLabel = $adminUsername;

                if ($adminId > 0) {
                    $adminLabel .= ' (#' . $adminId . ')';
                }

                $stamp = date('Y-m-d H:i:s');

                $actionText = match ($action) {
                    'validate'   => 'Marked as validated',
                    'unvalidate' => 'Marked as unvalidated',
                    'note'       => 'Added audit note',
                };

                $logLine = sprintf(
                    '[%s] %s by %s',
                    $stamp,
                    $actionText,
                    $adminLabel
                );

                if ($note !== '') {
                    $logLine .= ' | Note: ' . $note;
                }

                $oldLog = rtrim((string) ($contact['validation_log'] ?? ''));

                $newLog = $oldLog === ''
                    ? $logLine
                    : $oldLog . PHP_EOL . $logLine;

                $update = [
                    'validation_log' => $newLog,
                ];

                if ($action === 'validate') {
                    $update['validation'] = 1;
                    $update['validation_stamp'] = $stamp;
                    $update['lastupdate'] = $stamp;
                } elseif ($action === 'unvalidate') {
                    $update['validation'] = 0;
                    $update['validation_stamp'] = $stamp;
                    $update['lastupdate'] = $stamp;
                }
                    
                try {
                    $db->beginTransaction();
                    $currentDateTime = new \DateTime();
                    $stamp = $currentDateTime->format('Y-m-d H:i:s.v');
                    $db->update(
                        'contact',
                        $update,
                        ['identifier' => $identifier]
                    );
                    $db->commit();
                } catch (Exception $e) {
                    $db->rollBack();
                    $this->container->get('flash')->addMessage('error', 'Unable to update contact validation: ' . $e->getMessage());
                    return $response->withHeader('Location', '/contact/validate/'.$identifier)->withStatus(302);
                }

                $successMessage = match ($action) {
                    'validate'   => 'Contact has been marked as validated',
                    'unvalidate' => 'Contact has been marked as unvalidated',
                    'note'       => 'Audit note has been added',
                };
                unset($_SESSION['contacts_to_validate']);
                $this->container->get('flash')->addMessage('success', $successMessage);
                return $response->withHeader('Location', '/contact/validate/'.$identifier)->withStatus(302);
            } else {
                // Contact does not exist, redirect to the contacts view
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }
        }
    }

    public function identityContact(Request $request, Response $response) 
    {
        if (envi('MINIMUM_DATA') === 'true') {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }

        if ($request->getMethod() === 'POST') {
            $db = $this->container->get('db');
            $verifyPhone = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyPhone'");
            $verifyEmail = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyEmail'");
            $verifyPostal = $db->selectValue("SELECT value FROM settings WHERE name = 'verifyPostal'");
                    
            if ($verifyPhone === NULL && $verifyEmail === NULL && $verifyPostal === NULL) {
                // Redirect to the contacts view
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }

            // Retrieve POST data
            $data = $request->getParsedBody();
            $action = trim((string) ($data['action'] ?? ''));
            $note = trim((string) ($data['note'] ?? ''));
            // Get the current URI
            $uri = $request->getUri()->getPath();

            if (!empty($_SESSION['contacts_to_validate'])) {
                $identifier = $_SESSION['contacts_to_validate'][0];
            } else {
                $this->container->get('flash')->addMessage('error', 'No contact specified for validation');
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }
            $identifier = trim((string) $identifier);

            if (!preg_match('/^[a-zA-Z0-9\-]+$/', $identifier)) {
                $this->container->get('flash')->addMessage('error', 'Invalid contact ID format');
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }

            $contact = $db->selectRow('SELECT id, identifier, voice, fax, email, nin, nin_type, crdate, clid, disclose_voice, disclose_fax, disclose_email, validation, validation_stamp, validation_log FROM contact WHERE identifier = ?',
            [ $identifier ]);
            
            if ($_SESSION["auth_roles"] != 0) {
                $clid = $db->selectValue('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);
                $contact_clid = $contact['clid'];
                if ($contact_clid != $clid) {
                    return $response->withHeader('Location', '/contacts')->withStatus(302);
                }
            }
            
            if ($contact) {
                $level_name = 'idv-and-phone-verification';

                // Build request body
                $bodyArray = [
                    'levelName' => $level_name,
                    'userId' => $identifier,
                    'applicantIdentifiers' => [
                        'email' => $contact['email'],
                        'phone' => $contact['voice']
                    ],
                    'ttlInSecs' => 1800
                ];

                $body = json_encode($bodyArray);
                $path = '/resources/sdkIntegrations/levels/-/websdkLink';
                $ts = time();
                $signature = sign($ts, 'POST', $path, $body, envi('SUMSUB_KEY'));

                // Guzzle client
                $client = new \GuzzleHttp\Client([
                    'base_uri' => 'https://api.sumsub.com',
                    'headers' => [
                        'X-App-Token' => envi('SUMSUB_TOKEN'),
                        'X-App-Access-Ts' => $ts,
                        'X-App-Access-Sig' => $signature,
                        'Content-Type' => 'application/json',
                    ]
                ]);

                // Send request
                try {
                    $response = $client->post($path, ['body' => $body]);
                    $data = json_decode($response->getBody(), true);
                    $link = $data['url'];

                    $currentDateTime = new \DateTime();
                    $stamp = $currentDateTime->format('Y-m-d H:i:s.v');
                    $email = $db->selectValue('SELECT email FROM users WHERE id = ?', [$_SESSION['auth_user_id']]);
                    $registry = $db->selectValue('SELECT value FROM settings WHERE name = ?', ['company_name']);
                    $message = file_get_contents(__DIR__.'/../../resources/views/mail/validation.html');
                    $placeholders = ['{registry}', '{link}', '{app_name}', '{app_url}', '{identifier}'];
                    $replacements = [$registry, $link, envi('APP_NAME'), envi('APP_URL'), $contact['identifier']];
                    $message = str_replace($placeholders, $replacements, $message);   
                    $mailsubject = '[' . envi('APP_NAME') . '] Contact Verification Required';
                    $from = ['email'=>envi('MAIL_FROM_ADDRESS'), 'name'=>envi('MAIL_FROM_NAME')];
                    $to = ['email'=>$contact['email'], 'name'=>''];
                    // send message
                    Mail::send($mailsubject, $message, $from, $to);

                    $this->container->get('flash')->addMessage('info', 'Contact verification process initiated with SumSub on ' . $stamp);
                    return $response->withHeader('Location', '/contact/validate/'.$identifier)->withStatus(302);
                } catch (\GuzzleHttp\Exception\ClientException $e) {
                    $this->container->get('flash')->addMessage('error', 'Contact verification error: ' . $e->getMessage());
                    return $response->withHeader('Location', '/contact/validate/'.$identifier)->withStatus(302);
                }
            } else {
                // Contact does not exist, redirect to the contacts view
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }
        }
    }

    public function updateContactProcess(Request $request, Response $response)
    {
        if (envi('MINIMUM_DATA') === 'true') {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }

        if ($request->getMethod() === 'POST') {
            // Retrieve POST data
            $data = $request->getParsedBody();
            $db = $this->container->get('db');
            $secureAuthInfoTransfer = isSecureAuthInfoTransferEnabled($db);
            $iso3166 = new ISO3166();
            $countries = $iso3166->all();
            if (!empty($_SESSION['contacts_to_update'])) {
                $identifier = $_SESSION['contacts_to_update'][0];
            } else {
                $this->container->get('flash')->addMessage('error', 'No contact specified for update');
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }

            if ($_SESSION["auth_roles"] != 0) {
                $clid = $db->selectValue('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);
                $contact_clid = $db->selectValue('SELECT clid FROM contact WHERE identifier = ?', [$identifier]);
                if ($contact_clid != $clid) {
                    return $response->withHeader('Location', '/contacts')->withStatus(302);
                }
            } else {
                $clid = $db->selectValue('SELECT clid FROM contact WHERE identifier = ?', [$identifier]);
            }
          
            $postalInfoIntName = $data['intName'] ?? null;
            $postalInfoIntOrg = $data['org'] ?? null;
            $postalInfoIntStreet1 = $data['street1'] ?? null;
            $postalInfoIntStreet2 = $data['street2'] ?? null;
            $postalInfoIntStreet3 = $data['street3'] ?? null;
            $postalInfoIntCity = $data['city'] ?? null;
            $postalInfoIntSp = $data['sp'] ?? null;
            $postalInfoIntPc = $data['pc'] ?? null;
            $postalInfoIntCc = $data['cc'] ?? null;
            
            $postalInfoLocName = $data['locName'] ?? null;
            $postalInfoLocOrg = $data['locOrg'] ?? null;
            $postalInfoLocStreet1 = $data['locStreet1'] ?? null;
            $postalInfoLocStreet2 = $data['locStreet2'] ?? null;
            $postalInfoLocStreet3 = $data['locStreet3'] ?? null;
            $postalInfoLocCity = $data['locCity'] ?? null;
            $postalInfoLocSp = $data['locSP'] ?? null;
            $postalInfoLocPc = $data['locPC'] ?? null;
            $postalInfoLocCc = $data['locCC'] ?? null;
            
            $voice = $data['voice'] ?? null;
            $fax = $data['fax'] ?? null;
            $email = $data['email'] ?? null;
            $authInfo_pw = isset($data['authInfo']) && is_string($data['authInfo']) ? $data['authInfo'] : null;

            if (!$identifier) {
                $this->container->get('flash')->addMessage('error', 'Unable to update contact: Please provide a contact ID');
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }

            // Validation for contact ID
            $invalid_identifier = validate_identifier($identifier);
            if ($invalid_identifier) {
                $this->container->get('flash')->addMessage('error', $invalid_identifier);
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }
            
            if ($postalInfoIntName) {
                if (!$postalInfoIntName) {
                    $this->container->get('flash')->addMessage('error', 'Unable to update contact: Missing contact name');
                    return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                }

                if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntName) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntName)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid contact name');
                    return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                }

                if ($postalInfoIntOrg) {
                    if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntOrg) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntOrg)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid contact org');
                        return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                    }
                }

                if ($postalInfoIntStreet1) {
                    if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntStreet1) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntStreet1)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid contact street');
                        return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                    }
                }

                if ($postalInfoIntStreet2) {
                    if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntStreet2) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntStreet2)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid contact street');
                        return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                    }
                }

                if ($postalInfoIntStreet3) {
                    if (preg_match('/(^\-)|(^\,)|(^\.)|(\-\-)|(\,\,)|(\.\.)|(\-$)/', $postalInfoIntStreet3) || !preg_match('/^[a-zA-Z0-9\-\&\,\.\/\s]{5,}$/', $postalInfoIntStreet3)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid contact street');
                        return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                    }
                }

                if (preg_match('/(^\-)|(^\.)|(\-\-)|(\.\.)|(\.\-)|(\-\.)|(\-$)|(\.$)/', $postalInfoIntCity) || !preg_match('/^[a-z][a-z\-\.\'\s]{2,}$/i', $postalInfoIntCity)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid contact city');
                    return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                }

                if ($postalInfoIntSp) {
                    if (preg_match('/(^\-)|(^\.)|(\-\-)|(\.\.)|(\.\-)|(\-\.)|(\-$)|(\.$)/', $postalInfoIntSp) || !preg_match('/^[A-Z][a-zA-Z\-\.\s]{1,}$/', $postalInfoIntSp)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid contact state/province');
                        return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                    }
                }

                if ($postalInfoIntPc) {
                    if (preg_match('/(^\-)|(\-\-)|(\-$)/', $postalInfoIntPc) || !preg_match('/^[A-Z0-9\-\s]{3,}$/', $postalInfoIntPc)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid contact postal code');
                        return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                    }
                }

            }
            
            if ($postalInfoLocName) {
                if (!validateLocField($postalInfoLocName, 3)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid loc contact name');
                    return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                }

                if ($postalInfoLocOrg) {
                    if (!validateLocField($postalInfoLocOrg, 3)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid loc contact org');
                        return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                    }
                }

                if ($postalInfoLocStreet1) {
                    if (!validateLocField($postalInfoLocStreet1, 3)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid loc contact street');
                        return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                    }
                }

                if ($postalInfoLocStreet2) {
                    if (!validateLocField($postalInfoLocStreet2, 3)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid loc contact street 2');
                        return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                    }
                }

                if ($postalInfoLocStreet3) {
                    if (!validateLocField($postalInfoLocStreet3, 3)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid loc contact street 3');
                        return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                    }
                }

                if (!validateLocField($postalInfoLocCity, 3)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid loc contact city');
                    return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                }

                if ($postalInfoLocSp) {
                    if (!validateLocField($postalInfoLocSp, 2)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid loc contact state/province');
                        return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                    }
                }

                if ($postalInfoLocPc) {
                    if (!validateLocField($postalInfoLocPc, 3)) {
                        $this->container->get('flash')->addMessage('error', 'Unable to update contact: Invalid loc contact postal code');
                        return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                    }
                }
            }
            
            if ($voice && (!preg_match('/^\+\d{1,3}\.\d{1,14}$/', $voice) || strlen($voice) > 17)) {
                $this->container->get('flash')->addMessage('error', 'Unable to update contact: Voice must be (\+[0-9]{1,3}\.[0-9]{1,14})');
                return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
            }

            if ($fax && (!preg_match('/^\+\d{1,3}\.\d{1,14}$/', $fax) || strlen($fax) > 17)) {
                $this->container->get('flash')->addMessage('error', 'Unable to update contact: Fax must be (\+[0-9]{1,3}\.[0-9]{1,14})');
                return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
            }

            if (!validateUniversalEmail($email)) {
                $this->container->get('flash')->addMessage('error', 'Unable to update contact: Email address failed check');
                return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
            }

            if (!$secureAuthInfoTransfer) {
                if (!$authInfo_pw) {
                    $this->container->get('flash')->addMessage('error', 'Unable to update contact: Contact authinfo');
                    return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                }

                if ((strlen($authInfo_pw) < 6) || (strlen($authInfo_pw) > 64)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to update contact: Password needs to be at least 6 and up to 64 characters long');
                    return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                }

                if (!preg_match('/[A-Z]/', $authInfo_pw)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to update contact: Password should have both upper and lower case characters');
                    return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                }
            } elseif ($authInfo_pw !== null && $authInfo_pw !== '' && !isSecureAuthInfo($authInfo_pw)) {
                $this->container->get('flash')->addMessage('error', 'Unable to update contact: Non-empty authInfo must be 20 to 64 printable ASCII characters (25 if alphanumeric only)');
                return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
            }

            $disclose_voice = isset($data['disclose_voice']) ? 1 : 0;
            $disclose_fax = isset($data['disclose_fax']) ? 1 : 0;
            $disclose_email = isset($data['disclose_email']) ? 1 : 0;
            $disclose_name_int = isset($data['disclose_name_int']) ? 1 : 0;
            $disclose_name_loc = isset($data['disclose_name_loc']) ? 1 : 0;
            $disclose_org_int = isset($data['disclose_org_int']) ? 1 : 0;
            $disclose_org_loc = isset($data['disclose_org_loc']) ? 1 : 0;
            $disclose_addr_int = isset($data['disclose_addr_int']) ? 1 : 0;
            $disclose_addr_loc = isset($data['disclose_addr_loc']) ? 1 : 0;

            if ($data['nin']) {
                $nin = $data['nin'];
                $nin_type = (isset($data['isBusiness']) && $data['isBusiness'] === 'on') ? 'business' : 'personal';

                if (!preg_match('/\d/', $nin)) {
                    $this->container->get('flash')->addMessage('error', 'Unable to update contact: NIN should contain one or more numbers');
                    return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
                }
            }
            
            // Check if either postalInfoIntName or postalInfoLocName exists
            if (!$postalInfoIntName && !$postalInfoLocName) {
                $this->container->get('flash')->addMessage('error', 'Unable to update contact: At least one of the postal info types (INT or LOC) is required.');
                return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
            }
            
            try {
                $db->beginTransaction();
                $currentDateTime = new \DateTime();
                $update = $currentDateTime->format('Y-m-d H:i:s.v');
                $db->update(
                    'contact',
                    [
                        'voice' => $voice,
                        'voice_x' => null,
                        'fax' => $fax ?? null,
                        'fax_x' => null,
                        'email' => $email,
                        'nin' => $nin ?? null,
                        'nin_type' => $nin_type ?? null,
                        'upid' => $clid,
                        'lastupdate' => $update,
                        'disclose_voice' => $disclose_voice,
                        'disclose_fax' => $disclose_fax,
                        'disclose_email' => $disclose_email
                    ],
                    [
                        'identifier' => $identifier
                    ]
                );
                $contact_id = $db->selectValue(
                    'SELECT id FROM contact WHERE identifier = ?',
                    [$identifier]
                );

                if ($postalInfoIntName) {
                    $db->update(
                        envi('DB_DRIVER') === 'pgsql' ? 'contact_postalinfo' : 'contact_postalInfo',
                        [
                            'name' => $postalInfoIntName ?? null,
                            'org' => $postalInfoIntOrg ?? null,
                            'street1' => $postalInfoIntStreet1 ?? null,
                            'street2' => $postalInfoIntStreet2 ?? null,
                            'street3' => $postalInfoIntStreet3 ?? null,
                            'city' => $postalInfoIntCity ?? null,
                            'sp' => $postalInfoIntSp ?? null,
                            'pc' => $postalInfoIntPc ?? null,
                            'cc' => $postalInfoIntCc ?? null,
                            'disclose_name_int' => $disclose_name_int,
                            'disclose_org_int' => $disclose_org_int,
                            'disclose_addr_int' => $disclose_addr_int
                        ],
                        [
                            'contact_id' => $contact_id,
                            'type' => 'int',
                        ]
                    );
                }

                if ($postalInfoLocName) {
                    $does_it_exist = $db->selectValue("SELECT id FROM contact_postalInfo WHERE contact_id = ? AND type = 'loc'", [$contact_id]);
                    
                    if ($does_it_exist) {
                        $db->update(
                            envi('DB_DRIVER') === 'pgsql' ? 'contact_postalinfo' : 'contact_postalInfo',
                            [
                                'name' => $postalInfoLocName ?? null,
                                'org' => $postalInfoLocOrg ?? null,
                                'street1' => $postalInfoLocStreet1 ?? null,
                                'street2' => $postalInfoLocStreet2 ?? null,
                                'street3' => $postalInfoLocStreet3 ?? null,
                                'city' => $postalInfoLocCity ?? null,
                                'sp' => $postalInfoLocSp ?? null,
                                'pc' => $postalInfoLocPc ?? null,
                                'cc' => $postalInfoLocCc ?? null,
                                'disclose_name_loc' => $disclose_name_loc,
                                'disclose_org_loc' => $disclose_org_loc,
                                'disclose_addr_loc' => $disclose_addr_loc
                            ],
                            [
                                'contact_id' => $contact_id,
                                'type' => 'loc',
                            ]
                        );
                    } else {
                        $db->insert(
                            envi('DB_DRIVER') === 'pgsql' ? 'contact_postalinfo' : 'contact_postalInfo',
                            [
                                'contact_id' => $contact_id,
                                'type' => 'loc',
                                'name' => $postalInfoLocName ?? null,
                                'org' => $postalInfoLocOrg ?? null,
                                'street1' => $postalInfoLocStreet1 ?? null,
                                'street2' => $postalInfoLocStreet2 ?? null,
                                'street3' => $postalInfoLocStreet3 ?? null,
                                'city' => $postalInfoLocCity ?? null,
                                'sp' => $postalInfoLocSp ?? null,
                                'pc' => $postalInfoLocPc ?? null,
                                'cc' => $postalInfoLocCc ?? null,
                                'disclose_name_loc' => $disclose_name_loc,
                                'disclose_org_loc' => $disclose_org_loc,
                                'disclose_addr_loc' => $disclose_addr_loc
                            ]
                        );
                    }

                }

                if ($secureAuthInfoTransfer) {
                    if ($authInfo_pw !== null) {
                        storeAuthInfo($db, 'contact', (int)$contact_id, $authInfo_pw);
                    }
                } else {
                    $db->update(
                        envi('DB_DRIVER') === 'pgsql' ? 'contact_authinfo' : 'contact_authInfo',
                        [
                            'authinfo' => $authInfo_pw
                        ],
                        [
                            'contact_id' => $contact_id,
                            'authtype' => 'pw'
                        ]
                    );
                }

                $db->commit();
            } catch (Exception $e) {
                $db->rollBack();
                $this->container->get('flash')->addMessage('error', 'Database failure during update: ' . $e->getMessage());
                return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
            }

            unset($_SESSION['contacts_to_update']);
            $this->container->get('flash')->addMessage('success', 'Contact ' . $identifier . ' has been updated successfully on ' . $update);
            return $response->withHeader('Location', '/contact/update/'.$identifier)->withStatus(302);
        }
    }
    
    public function deleteContact(Request $request, Response $response, $args)
    {
        if (envi('MINIMUM_DATA') === 'true') {
            return $response->withHeader('Location', '/dashboard')->withStatus(302);
        }

        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/contacts')->withStatus(302);
        }

       // if ($request->getMethod() === 'POST') {
            $db = $this->container->get('db');
            // Get the current URI
            $uri = $request->getUri()->getPath();
        
            if ($args) {
                $args = trim($args);

                if (!preg_match('/^[a-zA-Z0-9\-]+$/', $args)) {
                    $this->container->get('flash')->addMessage('error', 'Invalid contact ID format');
                    return $response->withHeader('Location', '/contacts')->withStatus(302);
                }
            
                $contact = $db->selectRow('SELECT id, clid FROM contact WHERE identifier = ?',
                [ $args ]);
                $contact_id = $contact['id'];
                $registrar_id_contact = $contact['clid'];
                
                if ($_SESSION["auth_roles"] != 0) {
                    $clid = $db->selectValue('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);
                    if ($registrar_id_contact != $clid) {
                        return $response->withHeader('Location', '/contacts')->withStatus(302);
                    }
                }
                
                $is_linked_registrant = $db->selectRow('SELECT id FROM domain WHERE registrant = ?',
                [ $contact_id ]);
                
                if ($is_linked_registrant) {
                    $this->container->get('flash')->addMessage('error', 'This contact is associated with a domain as a registrant');
                    return $response->withHeader('Location', '/contacts')->withStatus(302);
                }
                    
                $is_linked_other = $db->selectRow('SELECT contact_id FROM domain_contact_map WHERE contact_id = ?',
                [ $contact_id ]);
                
                if ($is_linked_other) {
                    $this->container->get('flash')->addMessage('error', 'This contact is associated with a domain');
                    return $response->withHeader('Location', '/contacts')->withStatus(302);
                }

                $statuses = $db->select('SELECT status FROM contact_status WHERE contact_id = ?', [$contact_id]);

                foreach ($statuses as $status) {
                    if (preg_match('/.*(UpdateProhibited|DeleteProhibited)$/', $status['status']) || preg_match('/^pending/', $status['status'])) {
                        $this->container->get('flash')->addMessage('error', 'It has a status that does not allow deletion');
                        return $response->withHeader('Location', '/contacts')->withStatus(302);
                    }
                }

                $db->delete(
                    envi('DB_DRIVER') === 'pgsql' ? 'contact_postalinfo' : 'contact_postalInfo',
                    [
                        'contact_id' => $contact_id
                    ]
                );
                    
                $db->delete(
                    envi('DB_DRIVER') === 'pgsql' ? 'contact_authinfo' : 'contact_authInfo',
                    [
                        'contact_id' => $contact_id
                    ]
                );
                
                $db->delete(
                    'contact_status',
                    [
                        'contact_id' => $contact_id
                    ]
                );
                    
                $db->delete(
                    'contact',
                    [
                        'id' => $contact_id
                    ]
                );
                    
                $this->container->get('flash')->addMessage('success', 'Contact ' . $args . ' deleted successfully');
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            } else {
                // Redirect to the contacts view
                return $response->withHeader('Location', '/contacts')->withStatus(302);
            }
        
        //}

    }
    
    public function webhookSumsub(Request $request, Response $response)
    {
        $body = $request->getBody()->getContents();
        $data = json_decode($body, true);
        $db = $this->container->get('db');

        // Validate input
        if (!isset($data['externalUserId']) || !isset($data['type'])) {
            $response->getBody()->write('Missing required fields');
            return $response->withStatus(400);
        }

        $identifier = $data['externalUserId'];
        $type = $data['type'];

        // Only process applicantReviewed type
        if ($type === 'applicantReviewed') {
            $answer = $data['reviewResult']['reviewAnswer'] ?? null;
            switch ($answer) {
                case 'GREEN':
                    $verify = '4'; // verified
                    break;
                case 'RED':
                    $verify = '0'; // failed
                    break;
                default:
                    // Ignore anything else
                    $response->getBody()->write('Ignored (unhandled reviewAnswer)');
                    return $response->withStatus(202);
            }
            $v_log = $data; // store full webhook for audit
            $clid = $data['applicantId'] ?? null;

            $currentDateTime = new \DateTime();
            $stamp = $currentDateTime->format('Y-m-d H:i:s.v');
            
            $db->update(
                'contact',
                [
                    'validation' => $verify,
                    'validation_stamp' => $stamp,
                    'validation_log' => $_SESSION['auth_user_id'] . '|automatic|Validated via SumSub',
                    //'upid' => $clid,
                    'lastupdate' => $stamp
                ],
                [
                    'identifier' => $identifier
                ]
            );

            $response->getBody()->write('OK');
            return $response->withStatus(200);
        }

        $response->getBody()->write('Ignored');
        return $response->withStatus(202);
    }

}