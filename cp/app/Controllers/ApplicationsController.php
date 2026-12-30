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
use League\ISO3166\ISO3166;

class ApplicationsController extends Controller
{

    public function listApplications(Request $request, Response $response)
    {
        $db = $this->container->get('db');
        $launch_phases = $db->selectValue("SELECT value FROM settings WHERE name = 'launch_phases'");
        if ($launch_phases == 'on') {
            return view($response,'admin/domains/listApplications.twig');
        } else {
            $this->container->get('flash')->addMessage('info', 'Applications are disabled.');
            return $response->withHeader('Location', '/domains')->withStatus(302);
        }
    }

    public function createApplication(Request $request, Response $response)
    {
        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/applications')->withStatus(302);
        }

        if ($request->getMethod() === 'POST') {
            // Retrieve POST data
            $data = $request->getParsedBody();
            $db = $this->container->get('db');
            $secureAuthInfoTransfer = isSecureAuthInfoTransferEnabled($db);
            $domainName = $data['domainName'] ?? null;
            // Convert to Punycode if the domain is not in ASCII
            if (!mb_detect_encoding($domainName, 'ASCII', true)) {
                $convertedDomain = idn_to_ascii($domainName, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
                if ($convertedDomain === false) {
                    $this->container->get('flash')->addMessage('error', 'Application name conversion to Punycode failed');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                } else {
                    $domainName = $convertedDomain;
                }
            }
            $registrar_id = $data['registrar'] ?? null;
            $registrars = $db->select("SELECT id, clid, name FROM registrar");
            if ($_SESSION["auth_roles"] != 0) {
                $registrar = true;
            } else {
                $registrar = null;
            }
            
            $result = $db->selectRow('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);

            if ($_SESSION["auth_roles"] != 0) {
                $clid = $result['registrar_id'];
            } else {
                $clid = $registrar_id;
            }
      
            $contactRegistrant = $data['contactRegistrant'] ?? null;
            $contactAdmin = $data['contactAdmin'] ?? null;
            $contactTech = $data['contactTech'] ?? null;
            $contactBilling = $data['contactBilling'] ?? null;

            $phaseType = $data['phaseType'] ?? null;
            $phaseName = isset($data['phaseName']) && trim($data['phaseName']) !== '' ? $data['phaseName'] : null;

            $nameservers = !empty($data['nameserver']) ? $data['nameserver'] : null;
            $nameserver_ipv4 = !empty($data['nameserver_ipv4']) ? $data['nameserver_ipv4'] : null;
            $nameserver_ipv6 = !empty($data['nameserver_ipv6']) ? $data['nameserver_ipv6'] : null;

            $authInfo = isset($data['authInfo']) && is_string($data['authInfo']) ? $data['authInfo'] : null;
            $invalid_domain = validate_label($domainName, $db);
            
            $uploadedFiles = $request->getUploadedFiles();
            $smdFile = $uploadedFiles['smd'] ?? null;
            $smd = null;

            if ($phaseType === 'sunrise' || $phaseType === 'landrush') {
                if ($smdFile && $smdFile->getError() === UPLOAD_ERR_OK) {
                    $smd = $smdFile->getStream()->getContents();
                    $smd_filename = $smdFile->getClientFilename();
                    
                    if (pathinfo($smd_filename, PATHINFO_EXTENSION) !== 'smd') {
                        $this->container->get('flash')->addMessage('error', 'Only .smd files are allowed');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }
                } else {
                    $this->container->get('flash')->addMessage('error', 'SMD file upload failed');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }
            }

            if ($phaseType === 'custom' && empty($phaseName)) {
                $this->container->get('flash')->addMessage('error', 'Please provide a phase name when selecting the "Custom" phase type.');
                return $response->withHeader('Location', '/application/create')->withStatus(302);
            }

            if ($invalid_domain) {
                $this->container->get('flash')->addMessage('error', 'Error creating application: Invalid domain name');
                return $response->withHeader('Location', '/application/create')->withStatus(302);
            }

            $parts = extractDomainAndTLD($domainName, $db);
            $label = $parts['domain'];
            $domain_extension = $parts['tld'];
            
            $valid_tld = false;
            $result = $db->select('SELECT id, tld FROM domain_tld');

            foreach ($result as $row) {
                if ('.' . strtoupper($domain_extension) === strtoupper($row['tld'])) {
                    $valid_tld = true;
                    $tld_id = $row['id'];
                    break;
                }
            }

            if (!$valid_tld) {
                $this->container->get('flash')->addMessage('error', 'Error creating application: Invalid domain extension');
                return $response->withHeader('Location', '/application/create')->withStatus(302);
            }

            $domain_already_exist = $db->selectValue(
                'SELECT id FROM application WHERE name = ? and clid = ? and phase_type = ? LIMIT 1',
                [$domainName, $clid, $phaseType]
            );

            if ($domain_already_exist) {
                $this->container->get('flash')->addMessage('error', 'Error creating application: Application already exists');
                return $response->withHeader('Location', '/application/create')->withStatus(302);
            }
            
            $currentDateTime = new \DateTime();
            $currentDate = $currentDateTime->format('Y-m-d H:i:s.v'); // Current timestamp

            $phase_details = $db->selectValue(
                "SELECT phase_category 
                 FROM launch_phases 
                 WHERE tld_id = ? 
                 AND phase_type = ?
                 AND start_date <= ? 
                 AND (end_date >= ? OR end_date IS NULL)
                 ",
                [$tld_id, $phaseType, $currentDate, $currentDate]
            );

            $noticeid = null;
            $notafter = null;
            $accepted = null;

            if ($phase_details !== 'Application') {
                $this->container->get('flash')->addMessage('error', 'Error creating application: The launch phase ' . $phaseType . ' is improperly configured. Please check the settings or contact support.');
                return $response->withHeader('Location', '/application/create')->withStatus(302);
            }

            if ($phaseType === 'claims') {
                if (!isset($data['noticeid']) || $data['noticeid'] === '' ||
                    !isset($data['notafter']) || $data['notafter'] === '' ||
                    !isset($data['accepted']) || $data['accepted'] === '') {
                    $this->container->get('flash')->addMessage('error', "Error creating application: 'noticeid', 'notafter', or 'accepted' cannot be empty when phaseType is 'claims'");
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }

                $noticeid = $data['noticeid'];
                $notafter = $data['notafter'];
                $accepted = $data['accepted'];

                // Validate that acceptedDate is before notAfter
                try {
                    $acceptedDate = DateTime::createFromFormat('Y-m-d\TH:i:s.v\Z', $data['accepted']);
                    $notAfterDate = DateTime::createFromFormat('Y-m-d\TH:i:s.v\Z', $data['notafter']);
                    
                    if (!$acceptedDate || !$notAfterDate) {
                        $this->container->get('flash')->addMessage('error', "Invalid date format");
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    if ($acceptedDate >= $notAfterDate) {
                        $this->container->get('flash')->addMessage('error', "Invalid dates: acceptedDate must be before notAfter");
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }
                } catch (Exception $e) {
                    $this->container->get('flash')->addMessage('error', "Invalid date format");
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }

                if (!validateTcnId($domainName, $noticeid, $data['notafter'])) {
                    $this->container->get('flash')->addMessage('error', "Invalid TMCH claims noticeID format");
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }
            }

            if ($phaseType === 'sunrise') {
                if ($smd !== null && $smd !== '') {
                    // Extract the BASE64 encoded part
                    $beginMarker = "-----BEGIN ENCODED SMD-----";
                    $endMarker = "-----END ENCODED SMD-----";
                    $beginPos = strpos($smd, $beginMarker);
                    $endPos = strpos($smd, $endMarker);
                    if ($beginPos === false || $endPos === false || $endPos <= $beginPos) {
                        $this->container->get('flash')->addMessage('error', 'Invalid SMD file envelope.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    $beginPos += strlen($beginMarker);
                    $encodedSMD = preg_replace('/\s+/', '', substr($smd, $beginPos, $endPos - $beginPos));

                    // Decode and parse the signed XML without modifying it.
                    $xmlContent = base64_decode($encodedSMD, true);
                    if ($xmlContent === false) {
                        $this->container->get('flash')->addMessage('error', 'SMD contains invalid BASE64 data.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    $domDocument = new \DOMDocument();
                    $domDocument->preserveWhiteSpace = true;
                    $domDocument->formatOutput = false;
                    if (!$domDocument->loadXML($xmlContent, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $domDocument->doctype !== null) {
                        $this->container->get('flash')->addMessage('error', 'SMD contains invalid XML.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    $xpath = new \DOMXPath($domDocument);
                    $xpath->registerNamespace('smd', 'urn:ietf:params:xml:ns:signedMark-1.0');
                    $xpath->registerNamespace('mark', 'urn:ietf:params:xml:ns:mark-1.0');
                    $xpath->registerNamespace('ds', 'http://www.w3.org/2000/09/xmldsig#');

                    $signedMark = $domDocument->documentElement;
                    $signatureNodes = $xpath->query('//ds:Signature');
                    if (
                        !($signedMark instanceof \DOMElement) ||
                        $signedMark->localName !== 'signedMark' ||
                        $signedMark->namespaceURI !== 'urn:ietf:params:xml:ns:signedMark-1.0' ||
                        $signedMark->getAttribute('id') === '' ||
                        $signatureNodes === false ||
                        $signatureNodes->length !== 1
                    ) {
                        $this->container->get('flash')->addMessage('error', 'SMD has an invalid signed-mark structure.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    $signatureNode = $signatureNodes->item(0);
                    if (
                        !($signatureNode instanceof \DOMElement) ||
                        !($signatureNode->parentNode instanceof \DOMElement) ||
                        !$signatureNode->parentNode->isSameNode($signedMark)
                    ) {
                        $this->container->get('flash')->addMessage('error', 'SMD signature is not attached to the signed-mark root.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    $referenceNodes = $xpath->query('./ds:SignedInfo/ds:Reference', $signatureNode);
                    $expectedReference = '#' . $signedMark->getAttribute('id');
                    if (
                        $referenceNodes === false ||
                        $referenceNodes->length !== 1 ||
                        $referenceNodes->item(0)->getAttribute('URI') !== $expectedReference ||
                        $xpath->evaluate('string(./ds:SignedInfo/ds:CanonicalizationMethod/@Algorithm)', $signatureNode) !== \RobRichards\XMLSecLibs\XMLSecurityDSig::EXC_C14N ||
                        $xpath->evaluate('string(./ds:SignedInfo/ds:SignatureMethod/@Algorithm)', $signatureNode) !== \RobRichards\XMLSecLibs\XMLSecurityKey::RSA_SHA256 ||
                        $xpath->evaluate('string(./ds:SignedInfo/ds:Reference/ds:DigestMethod/@Algorithm)', $signatureNode) !== \RobRichards\XMLSecLibs\XMLSecurityDSig::SHA256
                    ) {
                        $this->container->get('flash')->addMessage('error', 'SMD uses an invalid signature profile.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    $certNodes = $xpath->query('./ds:KeyInfo/ds:X509Data/ds:X509Certificate', $signatureNode);
                    if ($certNodes === false || $certNodes->length !== 1) {
                        $this->container->get('flash')->addMessage('error', 'SMD must contain exactly one signing certificate.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    $certNode = $certNodes->item(0)->textContent;
                    $certBase64 = preg_replace('/\s+/', '', $certNode);
                    if ($certBase64 === '' || base64_decode($certBase64, true) === false) {
                        $this->container->get('flash')->addMessage('error', 'Invalid SMD certificate format.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    $certPem = "-----BEGIN CERTIFICATE-----\n" .
                               chunk_split($certBase64, 64, "\n") .
                               "-----END CERTIFICATE-----\n";

                    $tmchRoot = '/etc/ssl/certs/tmch.pem';
                    if (!is_readable($tmchRoot)) {
                        $this->container->get('flash')->addMessage('error', 'TMCH root certificate is missing on server.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    $certRes = openssl_x509_read($certPem);
                    if ($certRes === false) {
                        $this->container->get('flash')->addMessage('error', 'Invalid SMD certificate format.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    $ok = openssl_x509_checkpurpose($certRes, X509_PURPOSE_ANY, [$tmchRoot]);
                    if ($ok !== true && $ok !== 1) {
                        $this->container->get('flash')->addMessage('error', 'Error creating application: SMD certificate is not issued by the trusted TMCH root.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    // Load the SMD certificate
                    $x509 = new \phpseclib3\File\X509();
                    $cert = $x509->loadX509($certPem);
                    $serial = strtoupper($cert['tbsCertificate']['serialNumber']->toHex()); // serial as hex

                    // Get latest CRL from DB
                    $crlDer = $db->selectValue('SELECT content FROM tmch_crl ORDER BY update_timestamp DESC LIMIT 1');

                    if (!is_string($crlDer) || $crlDer === '') {
                        $this->container->get('flash')->addMessage('error', 'TMCH certificate revocation list is unavailable.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    // Load and parse the CRL
                    $crl = new \phpseclib3\File\X509();
                    $crlData = $crl->loadCRL($crlDer);
                    if (!is_array($crlData)) {
                        $this->container->get('flash')->addMessage('error', 'TMCH certificate revocation list is invalid.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    // Check revoked serials
                    $revoked = $crlData['tbsCertList']['revokedCertificates'] ?? [];
                    foreach ($revoked as $entry) {
                        $revokedSerial = strtoupper($entry['userCertificate']->toHex());
                        if ($revokedSerial === $serial) {
                            $this->container->get('flash')->addMessage('error', 'Error creating application: SMD certificate has been revoked.');
                            return $response->withHeader('Location', '/application/create')->withStatus(302);
                        }
                    }

                    // Verify both SignedInfo and the digest of the referenced signedMark.
                    try {
                        $dsig = new \RobRichards\XMLSecLibs\XMLSecurityDSig();
                        $locatedSignature = $dsig->locateSignature($domDocument);
                        if ($locatedSignature === null || !$locatedSignature->isSameNode($signatureNode)) {
                            throw new \RuntimeException('Unable to locate the expected SMD signature.');
                        }

                        $dsig->idKeys = ['id'];
                        $dsig->canonicalizeSignedInfo();

                        $key = new \RobRichards\XMLSecLibs\XMLSecurityKey(
                            \RobRichards\XMLSecLibs\XMLSecurityKey::RSA_SHA256,
                            ['type' => 'public']
                        );
                        $key->loadKey($certPem, false, true);

                        $dsig->validateReference();
                        $validatedNodes = $dsig->getValidatedNodes();
                        $validatedNode = is_array($validatedNodes) && count($validatedNodes) === 1
                            ? reset($validatedNodes)
                            : null;
                        if (
                            !($validatedNode instanceof \DOMElement) ||
                            !$validatedNode->isSameNode($signedMark) ||
                            $dsig->verify($key) !== 1
                        ) {
                            throw new \RuntimeException('SMD signature validation failed.');
                        }
                    } catch (\Throwable $e) {
                        $this->container->get('flash')->addMessage('error', 'Error creating application: The XML signature of the SMD file is not valid.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    // Read business data only from the node whose digest was validated.
                    $smdId = trim((string) $xpath->evaluate('string(./smd:id[1])', $signedMark));
                    $notBeforeValue = trim((string) $xpath->evaluate('string(./smd:notBefore[1])', $signedMark));
                    $notAfterValue = trim((string) $xpath->evaluate('string(./smd:notAfter[1])', $signedMark));
                    $markName = trim((string) $xpath->evaluate('string(.//mark:markName[1])', $signedMark));
                    $markId = trim((string) $xpath->evaluate('string(.//mark:id[1])', $signedMark));
                    $labels = [];
                    foreach ($xpath->query('.//mark:label', $signedMark) as $x_label) {
                        $labels[] = strtolower(trim($x_label->nodeValue));
                    }

                    if ($smdId === '' || $notBeforeValue === '' || $notAfterValue === '' || $markName === '' || $markId === '') {
                        $this->container->get('flash')->addMessage('error', 'Error creating application: SMD is missing required signed data.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    $isRevoked = $db->selectValue(
                        "SELECT 1 FROM tmch_revocation WHERE smd_id = ?",
                        [ $smdId ]
                    );
                    if ($isRevoked) {
                        $this->container->get('flash')->addMessage('error', 'Error creating application: SMD certificate has been revoked');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    try {
                        $notBefore = new \DateTime($notBeforeValue);
                        $notafter = new \DateTime($notAfterValue);
                    } catch (\Throwable $e) {
                        $this->container->get('flash')->addMessage('error', 'Error creating application: SMD contains invalid validity dates.');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    if (!in_array(strtolower($label), $labels, true)) {
                        $this->container->get('flash')->addMessage('error', 'Error creating application: SMD file is not valid for the application being created');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    // Check if current date and time is between notBefore and notAfter
                    $now = new \DateTime();
                    if (!($now >= $notBefore && $now <= $notafter)) {
                        $this->container->get('flash')->addMessage('error', 'Error creating application: Current time is outside the valid range in the SMD file');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }

                    $accepted = (new \DateTime())->format('Y-m-d H:i:s.v');
                } else {
                    $this->container->get('flash')->addMessage('error', "Error creating application: SMD upload is required in the 'sunrise' phase.");
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }
            }

            $domain_already_reserved = $db->selectValue(
                'SELECT id FROM reserved_domain_names WHERE name = ? LIMIT 1',
                [$label]
            );

            if ($domain_already_reserved) {
                $this->container->get('flash')->addMessage('error', 'Error creating application: Domain name in application is reserved or restricted');
                return $response->withHeader('Location', '/application/create')->withStatus(302);
            }
       
            $date_add = 0;

            $result = $db->selectRow('SELECT accountBalance AS "accountBalance", creditLimit AS "creditLimit", currency FROM registrar WHERE id = ?', [$clid]);

            $registrar_balance = $result['accountBalance'];
            $creditLimit = $result['creditLimit'];
            $currency = $result['currency'];
            
            $returnValue = getDomainPrice($db, $domainName, $tld_id, $date_add, 'create', $clid, $currency);
            $price = $returnValue['price'];

            if (!isset($price) || ($returnValue['type'] ?? 'not_found') === 'not_found') {
                $this->container->get('flash')->addMessage('error', 'Error creating application: The price, period and currency for such TLD are not declared');
                return $response->withHeader('Location', '/application/create')->withStatus(302);
            }

            if (($registrar_balance + $creditLimit) < $price) {
                $this->container->get('flash')->addMessage('error', 'Error creating application: Low credit: minimum threshold reached');
                return $response->withHeader('Location', '/application/create')->withStatus(302);
            }
            
            $nameservers = array_filter($data['nameserver'] ?? [], function($value) {
                return !empty($value) && $value !== null;
            });
            $nameserver_ipv4 = array_filter($data['nameserver_ipv4'] ?? [], function($value) {
                return !empty($value) && $value !== null;
            });
            $nameserver_ipv6 = array_filter($data['nameserver_ipv6'] ?? [], function($value) {
                return !empty($value) && $value !== null;
            });
            
            if (!empty($nameservers)) {
                if (hasLockedHostParent($db, $nameservers, newOnly: true)) {
                    $this->container->get('flash')->addMessage('error', 'Host changes are prohibited by the parent domain');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }

                if (count($nameservers) !== count(array_unique($nameservers))) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: Duplicate nameservers detected. Please provide unique nameservers.');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }
                
                foreach ($nameservers as $index => $nameserver) {
                    if (preg_match("/^-|^\.-|-\.$|^\.$/", $nameserver)) {
                        $this->container->get('flash')->addMessage('error', 'Error creating application: Invalid hostName');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }
                    
                    if (!preg_match('/^([A-Z0-9]([A-Z0-9-]{0,61}[A-Z0-9]){0,1}\.){1,125}[A-Z0-9]([A-Z0-9-]{0,61}[A-Z0-9])$/i', $nameserver) && strlen($nameserver) < 254) {
                        $this->container->get('flash')->addMessage('error', 'Error creating application: Invalid hostName');
                        return $response->withHeader('Location', '/application/create')->withStatus(302);
                    }
                }
            }
            
            if ($contactRegistrant) {
                $validRegistrant = validate_identifier($contactRegistrant);
                $row = $db->selectRow('SELECT id, clid FROM contact WHERE identifier = ?', [$contactRegistrant]);

                if (!$row) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: Registrant does not exist');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }

                if ($clid != $row['clid']) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: The contact requested in the command does NOT belong to the current registrar');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }
            }
            
            if ($contactAdmin) {
                $validAdmin = validate_identifier($contactAdmin);
                $row = $db->selectRow('SELECT id, clid FROM contact WHERE identifier = ?', [$contactAdmin]);

                if (!$row) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: Admin contact does not exist');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }

                if ($clid != $row['clid']) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: The contact requested in the command does NOT belong to the current registrar');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }
            }
            
            if ($contactTech) {
                $validTech = validate_identifier($contactTech);
                $row = $db->selectRow('SELECT id, clid FROM contact WHERE identifier = ?', [$contactTech]);

                if (!$row) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: Tech contact does not exist');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }

                if ($clid != $row['clid']) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: The contact requested in the command does NOT belong to the current registrar');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }
            }
            
            if ($contactBilling) {
                $validBilling = validate_identifier($contactBilling);
                $row = $db->selectRow('SELECT id, clid FROM contact WHERE identifier = ?', [$contactBilling]);

                if (!$row) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: Billing contact does not exist');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }

                if ($clid != $row['clid']) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: The contact requested in the command does NOT belong to the current registrar');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }
            }
            
            if (!$secureAuthInfoTransfer) {
                if (!$authInfo) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: Missing application authinfo');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }

                if (strlen($authInfo) < 6 || strlen($authInfo) > 16) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: Password needs to be at least 6 and up to 16 characters long');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }

                if (!preg_match('/[A-Z]/', $authInfo)) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: Password should have both upper and lower case characters');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }
            } elseif ($authInfo === null) {
                $this->container->get('flash')->addMessage('error', 'Error creating application: Missing application authinfo');
                return $response->withHeader('Location', '/application/create')->withStatus(302);
            } elseif ($authInfo !== '' && !isSecureAuthInfo($authInfo)) {
                $this->container->get('flash')->addMessage('error', 'Error creating application: Non-empty authInfo must be 20 to 64 printable ASCII characters (25 if alphanumeric only)');
                return $response->withHeader('Location', '/application/create')->withStatus(302);
            }

            $registrant_id = $db->selectValue(
                'SELECT id FROM contact WHERE identifier = ? LIMIT 1',
                [$contactRegistrant]
            );

            try {
                $db->beginTransaction();
                
                $currentDateTime = new \DateTime();
                $crdate = $currentDateTime->format('Y-m-d H:i:s.v'); // Current timestamp

                $db->insert('application', [
                    'name' => $domainName,
                    'tldid' => $tld_id,
                    'registrant' => $registrant_id,
                    'crdate' => $crdate,
                    'exdate' => null,
                    'lastupdate' => null,
                    'clid' => $clid,
                    'crid' => $clid,
                    'upid' => null,
                    'trdate' => null,
                    'trstatus' => null,
                    'reid' => null,
                    'redate' => null,
                    'acid' => null,
                    'acdate' => null,            
                    'authtype' => 'pw',
                    'authinfo' => $secureAuthInfoTransfer ? ($authInfo === '' ? null : hashAuthInfo($authInfo)) : $authInfo,
                    'phase_name' => $phaseName ?? null,
                    'phase_type' => $phaseType ?? 'none',
                    'smd' => $smd ?? null,
                    'tm_smd_id' => $markId ?? null,
                    'tm_notice_id' => $noticeid ?? null,
                    'tm_notice_accepted' => $accepted ?? null,
                    'tm_notice_expires' => isset($notafter) ? ($notafter instanceof \DateTime ? $notafter->format('Y-m-d H:i:s.v') : $notafter) : null
                ]);
                $domain_id = $db->getlastInsertId(envi('DB_DRIVER') === 'pgsql' ? 'application_id_seq' : null);
                
                $uuid = createUuidFromId($domain_id);
                
                $db->update(
                    'application',
                    [
                        'application_id' => $uuid
                    ],
                    [
                        'id' => $domain_id
                    ]
                );
                
                $db->insert('application_status', [
                    'domain_id' => $domain_id,
                    'status' => 'pendingValidation'
                ]);

                if (!debitRegistrarBalance($db, (int)$clid, $price)) {
                    throw new \RuntimeException('Low credit: minimum threshold reached');
                }

                $db->exec(
                    'INSERT INTO payment_history (registrar_id, date, description, amount) VALUES (?, CURRENT_TIMESTAMP(3), ?, ?)',
                    [$clid, "create application for $domainName for period $date_add MONTH", "-$price"]
                );

                $row = $db->selectRow(
                    'SELECT crdate FROM application WHERE id = ? LIMIT 1',
                    [$domain_id]
                );
                $from = $row['crdate'];

                $currentDateTime = new \DateTime();
                $stdate = $currentDateTime->format('Y-m-d H:i:s.v');
                $db->insert(
                    'statement',
                    [
                        'registrar_id' => $clid,
                        'date' => $stdate,
                        'command' => 'create',
                        'domain_name' => $domainName,
                        'length_in_months' => 0,
                        'fromS' => $from,
                        'toS' => $from,
                        'amount' => $price
                    ]
                );

                if (!empty($nameservers)) {
                    foreach ($nameservers as $index => $nameserver) {
                        
                        $internal_host = false;
                        
                        $result = $db->select('SELECT tld FROM domain_tld');

                        foreach ($result as $row) {
                            if ('.' . strtoupper($domain_extension) === strtoupper($row['tld'])) {
                                $internal_host = true;
                                break;
                            }
                        }

                        $hostName_already_exist = $db->selectValue(
                            'SELECT id FROM host WHERE name = ? LIMIT 1',
                            [$nameserver]
                        );

                        if ($hostName_already_exist) {
                            $domain_host_map_id = $db->selectValue(
                                'SELECT domain_id FROM application_host_map WHERE domain_id = ? AND host_id = ? LIMIT 1',
                                [$domain_id, $hostName_already_exist]
                            );

                            if (!$domain_host_map_id) {
                                $db->insert(
                                    'application_host_map',
                                    [
                                        'domain_id' => $domain_id,
                                        'host_id' => $hostName_already_exist
                                    ]
                                );
                            } else {
                                $currentDateTime = new \DateTime();
                                $logdate = $currentDateTime->format('Y-m-d H:i:s.v');
                                $db->insert(
                                    'error_log',
                                    [
                                        'channel' => 'control_panel',
                                        'level' => 300,
                                        'level_name' => 'WARNING',
                                        'message' => "Application: $domainName; hostName: $nameserver - is duplicated",
                                        'context' => json_encode([
                                            'registrar_id' => $clid, 
                                            'domain' => $domainName, 
                                            'host' => $nameserver
                                        ]),
                                        'extra' => json_encode([]),
                                        'created_at' => $logdate
                                    ]
                                );
                            }
                        } else {
                            $currentDateTime = new \DateTime();
                            $host_date = $currentDateTime->format('Y-m-d H:i:s.v');
                            
                            if ($internal_host) {
                                $db->insert(
                                    'host',
                                    [
                                        'name' => $nameserver,
                                        'domain_id' => $domain_id,
                                        'clid' => $clid,
                                        'crid' => $clid,
                                        'crdate' => $host_date
                                    ]
                                );
                                $host_id = $db->getlastInsertId(envi('DB_DRIVER') === 'pgsql' ? 'host_id_seq' : null);
                            } else {
                                $db->insert(
                                    'host',
                                    [
                                        'name' => $nameserver,
                                        'clid' => $clid,
                                        'crid' => $clid,
                                        'crdate' => $host_date
                                    ]
                                );
                                $host_id = $db->getlastInsertId(envi('DB_DRIVER') === 'pgsql' ? 'host_id_seq' : null);
                            }

                            $db->insert(
                                'application_host_map',
                                [
                                    'domain_id' => $domain_id,
                                    'host_id' => $host_id
                                ]
                            );
                            
                            $db->insert(
                                'host_status',
                                [
                                    'status' => 'ok',
                                    'host_id' => $host_id
                                ]
                            );
                            
                            if ($internal_host) {
                                if (empty($nameserver_ipv4[$index]) && empty($nameserver_ipv6[$index])) {
                                    $db->rollBack();
                                    $this->container->get('flash')->addMessage('error', 'Error creating application: No IPv4 or IPv6 addresses provided for internal host');
                                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                                }
    
                                if (isset($nameserver_ipv4[$index]) && !empty($nameserver_ipv4[$index])) {
                                    $ipv4 = normalize_v4_address($nameserver_ipv4[$index]);
                                    
                                    $db->insert(
                                        'host_addr',
                                        [
                                            'host_id' => $host_id,
                                            'addr' => $ipv4,
                                            'ip' => 'v4'
                                        ]
                                    );
                                }

                                if (isset($nameserver_ipv6[$index]) && !empty($nameserver_ipv6[$index])) {
                                    $ipv6 = normalize_v6_address($nameserver_ipv6[$index]);
                                    
                                    $db->insert(
                                        'host_addr',
                                        [
                                            'host_id' => $host_id,
                                            'addr' => $ipv6,
                                            'ip' => 'v6'
                                        ]
                                    );
                                }
                            }
                            
                        }
                    }
                }
                
                $contacts = [
                    'admin' => $data['contactAdmin'] ?? null,
                    'tech' => $data['contactTech'] ?? null,
                    'billing' => $data['contactBilling'] ?? null
                ];

                foreach ($contacts as $type => $contact) {
                    if ($contact !== null) {
                        $contact_id = $db->selectValue(
                            'SELECT id FROM contact WHERE identifier = ? LIMIT 1',
                            [$contact]
                        );

                        // Check if $contact_id is not null before insertion
                        if ($contact_id !== null) {
                            $db->insert(
                                'application_contact_map',
                                [
                                    'domain_id' => $domain_id,
                                    'contact_id' => $contact_id,
                                    'type' => $type
                                ]
                            );
                        }
                    }
                }

                $db->insert('error_log', [
                    'channel' => 'applications',
                    'level' => 250,
                    'level_name' => 'NOTICE',
                    'message' => "User {$_SESSION['auth_user_id']} from registrar {$clid} created a domain application: {$domainName}",
                    'context' => json_encode([
                        'domain_name' => $domainName,
                        'user_id' => $_SESSION['auth_user_id'],
                        'registrar' => $clid,
                        'status' => 'pending'
                    ]),
                    'extra' => json_encode([
                        'received_on' => date('Y-m-d H:i:s'),
                        'read_on' => null,
                        'is_read' => false,
                        'message_type' => 'application_creation'
                    ])
                ]);

                $db->commit();
            } catch (\Throwable $e) {
                if ($db->isTransactionActive()) {
                    $db->rollBack();
                }
                $this->container->get('flash')->addMessage('error', 'Database failure: ' . $e->getMessage());
                return $response->withHeader('Location', '/application/create')->withStatus(302);
            } finally {
                if ($db->isTransactionActive()) {
                    $db->rollBack();
                }
            }
            
            $crdate = $db->selectValue(
                "SELECT crdate FROM application WHERE id = ? LIMIT 1",
                [$domain_id]
            );
            
            $this->container->get('flash')->addMessage('success', 'Application ' . $domainName . ' has been created successfully on ' . $crdate);
            return $response->withHeader('Location', '/applications')->withStatus(302);
        }

        $db = $this->container->get('db');
        $registrars = $db->select("SELECT id, clid, name FROM registrar");
        if ($_SESSION["auth_roles"] != 0) {
            $registrar = true;
        } else {
            $registrar = null;
        }

        $iso3166 = new ISO3166();
        $countries = $iso3166->all();

        // Default view for GET requests or if POST data is not set
        $launch_phases = $db->selectValue("SELECT value FROM settings WHERE name = 'launch_phases'");
        if ($launch_phases == 'on') {
            return view($response,'admin/domains/createApplication.twig', [
                'registrars' => $registrars,
                'countries' => $countries,
                'registrar' => $registrar,
                'secureAuthInfoTransfer' => isSecureAuthInfoTransferEnabled($db),
            ]);
        } else {
            $this->container->get('flash')->addMessage('info', 'Applications are disabled.');
            return $response->withHeader('Location', '/domains')->withStatus(302);
        }
    }
    
    public function viewApplication(Request $request, Response $response, $args) 
    {
        $db = $this->container->get('db');
        // Get the current URI
        $uri = $request->getUri()->getPath();

        if ($args) {
            $args = strtolower(trim($args));

            if (!ctype_digit($args)) {
                $this->container->get('flash')->addMessage('error', 'Invalid domain name format');
                return $response->withHeader('Location', '/applications')->withStatus(302);
            }
        
            $domain = $db->selectRow('SELECT id, name, registrant, crdate, clid, idnlang, authinfo, authtype, phase_name, phase_type, smd, application_id FROM application WHERE id = ?',
            [ $args ]);

            if ($domain) {
                $secureAuthInfoTransfer = isSecureAuthInfoTransferEnabled($db);
                if ($secureAuthInfoTransfer) {
                    $domain['authinfo'] = null;
                }
                $registrars = $db->selectRow('SELECT id, clid, name FROM registrar WHERE id = ?', [$domain['clid']]);

                // Check if the user is not an admin (assuming role 0 is admin)
                if ($_SESSION["auth_roles"] != 0) {
                    $userRegistrars = $db->select('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);

                    // Assuming $userRegistrars returns an array of arrays, each containing 'registrar_id'
                    $userRegistrarIds = array_column($userRegistrars, 'registrar_id');

                    // Check if the registrar's ID is in the user's list of registrar IDs
                    if (!in_array($registrars['id'], $userRegistrarIds)) {
                        // Redirect to the applications view if the user is not authorized for this contact
                        return $response->withHeader('Location', '/applications')->withStatus(302);
                    }
                }
                
                $domainRegistrant = $db->selectRow('SELECT identifier FROM contact WHERE id = ?',
                [ $domain['registrant'] ]);
                $domainStatus = $db->select('SELECT status FROM application_status WHERE domain_id = ?',
                [ $domain['id'] ]);
                $domainHostsQuery = '
                    SELECT dhm.id, dhm.domain_id, dhm.host_id, h.name
                    FROM application_host_map dhm
                    JOIN host h ON dhm.host_id = h.id
                    WHERE dhm.domain_id = ?';

                $domainHosts = $db->select($domainHostsQuery, [$domain['id']]);
                $domainContactsQuery = '
                    SELECT dcm.id, dcm.domain_id, dcm.contact_id, dcm.type, c.identifier 
                    FROM application_contact_map dcm
                    JOIN contact c ON dcm.contact_id = c.id
                    WHERE dcm.domain_id = ?';
                $domainContacts = $db->select($domainContactsQuery, [$domain['id']]);

                if (strpos($domain['name'], 'xn--') === 0) {
                    $domain['name_o'] = $domain['name'];
                    $domain['name'] = idn_to_utf8($domain['name'], IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
                } else {
                    $domain['name_o'] = $domain['name'];
                }

                return view($response,'admin/domains/viewApplication.twig', [
                    'domain' => $domain,
                    'domainStatus' => $domainStatus,
                    'domainRegistrant' => $domainRegistrant,
                    'domainHosts' => $domainHosts,
                    'domainContacts' => $domainContacts,
                    'registrars' => $registrars,
                    'currentUri' => $uri
                ]);
            } else {
                // Domain does not exist, redirect to the applications view
                return $response->withHeader('Location', '/applications')->withStatus(302);
            }

        } else {
            // Redirect to the applications view
            return $response->withHeader('Location', '/applications')->withStatus(302);
        }

    }
    
    public function updateApplication(Request $request, Response $response, $args)
    {
        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/applications')->withStatus(302);
        }

        $db = $this->container->get('db');
        $registrars = $db->select("SELECT id, clid, name FROM registrar");
        if ($_SESSION["auth_roles"] != 0) {
            $registrar = true;
        } else {
            $registrar = null;
        }
        
        $uri = $request->getUri()->getPath();

        if ($args) {
            $args = strtolower(trim($args));

            if (!ctype_digit($args)) {
                $this->container->get('flash')->addMessage('error', 'Invalid domain name format');
                return $response->withHeader('Location', '/applications')->withStatus(302);
            }

            $domain = $db->selectRow('SELECT id, name, registrant, crdate, phase_name, phase_type, clid, application_id FROM application WHERE id = ?',
            [ $args ]);

            if ($domain) {
                $registrars = $db->selectRow('SELECT id, clid, name FROM registrar WHERE id = ?', [$domain['clid']]);

                // Check if the user is not an admin (assuming role 0 is admin)
                if ($_SESSION["auth_roles"] != 0) {
                    $userRegistrars = $db->select('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);

                    // Assuming $userRegistrars returns an array of arrays, each containing 'registrar_id'
                    $userRegistrarIds = array_column($userRegistrars, 'registrar_id');

                    // Check if the registrar's ID is in the user's list of registrar IDs
                    if (!in_array($registrars['id'], $userRegistrarIds)) {
                        // Redirect to the applications view if the user is not authorized for this contact
                        return $response->withHeader('Location', '/applications')->withStatus(302);
                    }
                }
                
                $domainRegistrant = $db->selectRow('SELECT identifier FROM contact WHERE id = ?',
                [ $domain['registrant'] ]);
                $domainStatus = $db->select('SELECT status FROM application_status WHERE domain_id = ?',
                [ $domain['id'] ]);
                $domainHostsQuery = '
                    SELECT dhm.id, dhm.domain_id, dhm.host_id, h.name
                    FROM application_host_map dhm
                    JOIN host h ON dhm.host_id = h.id
                    WHERE dhm.domain_id = ?';

                $domainHosts = $db->select($domainHostsQuery, [$domain['id']]);
                $domainContactsQuery = '
                    SELECT dcm.id, dcm.domain_id, dcm.contact_id, dcm.type, c.identifier 
                    FROM application_contact_map dcm
                    JOIN contact c ON dcm.contact_id = c.id
                    WHERE dcm.domain_id = ?';
                $domainContacts = $db->select($domainContactsQuery, [$domain['id']]);
                
                $csrfTokenName = $this->container->get('csrf')->getTokenName();
                $csrfTokenValue = $this->container->get('csrf')->getTokenValue();
                
                if (strpos($domain['name'], 'xn--') === 0) {
                    $domain['punycode'] = $domain['name'];
                    $domain['name'] = idn_to_utf8($domain['name'], IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
                } else {
                    $domain['punycode'] = $domain['name'];
                }
                $_SESSION['applications_to_update'] = [$domain['id']];

                return view($response,'admin/domains/updateApplication.twig', [
                    'domain' => $domain,
                    'domainStatus' => $domainStatus,
                    'domainRegistrant' => $domainRegistrant,
                    'domainHosts' => $domainHosts,
                    'domainContacts' => $domainContacts,
                    'registrar' => $registrars,
                    'currentUri' => $uri,
                    'csrfTokenName' => $csrfTokenName,
                    'csrfTokenValue' => $csrfTokenValue
               ]);
            } else {
                // Domain does not exist, redirect to the applications view
                return $response->withHeader('Location', '/applications')->withStatus(302);
            }

        } else {
            // Redirect to the applications view
            return $response->withHeader('Location', '/applications')->withStatus(302);
        }
    }
    
    public function updateApplicationProcess(Request $request, Response $response)
    {
        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/applications')->withStatus(302);
        }

        if ($request->getMethod() === 'POST') {
            // Retrieve POST data
            $data = $request->getParsedBody();
            $db = $this->container->get('db');
            if (!empty($_SESSION['applications_to_update'])) {
                $applicationId = (int)$_SESSION['applications_to_update'][0];
            } else {
                $this->container->get('flash')->addMessage('error', 'No application specified for update');
                return $response->withHeader('Location', '/applications')->withStatus(302);
            }
            $application = $db->selectRow('SELECT id, name, clid FROM application WHERE id = ?', [$applicationId]);
            if (!$application) {
                return $response->withHeader('Location', '/applications')->withStatus(302);
            }
            $domain_id = $application['id'];
            $domainName = $application['name'];
            
            if ($_SESSION["auth_roles"] != 0) {
                $clid = $db->selectValue('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);
                $domain_clid = $application['clid'];
                if ($domain_clid != $clid) {
                    return $response->withHeader('Location', '/applications')->withStatus(302);
                }
            } else {
                $clid = $application['clid'];
            }
            
            $results = $db->select(
                'SELECT status FROM application_status WHERE domain_id = ?',
                [ $domain_id ]
            );

            foreach ($results as $row) {
                $status = $row['status'];
                if (preg_match('/.*(serverUpdateProhibited)$/', $status) || preg_match('/^pendingTransfer/', $status)) {
                    $this->container->get('flash')->addMessage('error', 'It has a status that does not allow update, first change the status');
                    return $response->withHeader('Location', '/application/update/'.$applicationId)->withStatus(302);
                }
            }
  
            $nameservers = $data['nameserver'] ?? [];

            if (hasLockedHostParent($db, $nameservers, newOnly: true)) {
                $this->container->get('flash')->addMessage('error', 'Host changes are prohibited by the parent domain');
                return $response->withHeader('Location', '/application/update/'.$applicationId)->withStatus(302);
            }

            try {
                $db->beginTransaction();
                
                $currentDateTime = new \DateTime();
                $update = $currentDateTime->format('Y-m-d H:i:s.v'); // Current timestamp

                $db->update('application', [
                    'lastupdate' => $update,
                    'upid' => $clid
                ],
                [
                    'id' => $domain_id
                ]
                );

                foreach ($nameservers as $index => $nameserver) {
                    if (preg_match("/^-|^\.-|-\.$|^\.$/", $nameserver)) {
                        $this->container->get('flash')->addMessage('error', 'Invalid hostName');
                        return $response->withHeader('Location', '/application/update/'.$applicationId)->withStatus(302);
                    }
                    
                    if (!preg_match('/^([A-Z0-9]([A-Z0-9-]{0,61}[A-Z0-9]){0,1}\.){1,125}[A-Z0-9]([A-Z0-9-]{0,61}[A-Z0-9])$/i', $nameserver) && strlen($nameserver) < 254) {
                        $this->container->get('flash')->addMessage('error', 'Invalid hostName');
                        return $response->withHeader('Location', '/application/update/'.$applicationId)->withStatus(302);
                    }
                
                    $hostName_already_exist = $db->selectValue(
                        'SELECT id FROM host WHERE name = ? LIMIT 1',
                        [$nameserver]
                    );

                    if ($hostName_already_exist) {
                        $domain_host_map_id = $db->selectValue(
                            'SELECT domain_id FROM application_host_map WHERE domain_id = ? AND host_id = ? LIMIT 1',
                            [$domain_id, $hostName_already_exist]
                        );

                        if (!$domain_host_map_id) {
                            $db->insert(
                                'application_host_map',
                                [
                                    'domain_id' => $domain_id,
                                    'host_id' => $hostName_already_exist
                                ]
                            );
                        } else {
                            $host_map_id = $db->selectValue(
                                'SELECT id FROM application_host_map WHERE domain_id = ? AND host_id = ? LIMIT 1',
                                [$domain_id, $hostName_already_exist]
                            );
                            
                            $db->update(
                                'application_host_map',
                                [
                                    'host_id' => $hostName_already_exist
                                ],
                                [
                                    'domain_id' => $domain_id,
                                    'id' => $host_map_id
                                ]
                            );
                        }
                    } else {
                        $currentDateTime = new \DateTime();
                        $host_date = $currentDateTime->format('Y-m-d H:i:s.v');
                        $db->insert(
                            'host',
                            [
                                'name' => $nameserver,
                                'domain_id' => $domain_id,
                                'clid' => $clid,
                                'crid' => $clid,
                                'crdate' => $host_date
                            ]
                        );
                        $host_id = $db->getlastInsertId(envi('DB_DRIVER') === 'pgsql' ? 'host_id_seq' : null);

                        $db->insert(
                            'application_host_map',
                            [
                                'domain_id' => $domain_id,
                                'host_id' => $host_id
                            ]
                        );
                        
                        $db->insert(
                            'host_status',
                            [
                                'status' => 'ok',
                                'host_id' => $host_id
                            ]
                        );
                        
                        if (isset($nameserver_ipv4[$index]) && !empty($nameserver_ipv4[$index])) {
                            $ipv4 = normalize_v4_address($nameserver_ipv4[$index]);
                            
                            $db->insert(
                                'host_addr',
                                [
                                    'host_id' => $host_id,
                                    'addr' => $ipv4,
                                    'ip' => 'v4'
                                ]
                            );
                        }

                        if (isset($nameserver_ipv6[$index]) && !empty($nameserver_ipv6[$index])) {
                            $ipv6 = normalize_v6_address($nameserver_ipv6[$index]);
                            
                            $db->insert(
                                'host_addr',
                                [
                                    'host_id' => $host_id,
                                    'addr' => $ipv6,
                                    'ip' => 'v6'
                                ]
                            );
                        }
                        
                    }
                }

                $db->commit();
            } catch (Exception $e) {
                $db->rollBack();
                $this->container->get('flash')->addMessage('error', 'Database failure during update: ' . $e->getMessage());
                return $response->withHeader('Location', '/application/update/'.$applicationId)->withStatus(302);
            } catch (\Pinga\Db\Throwable\IntegrityConstraintViolationException $e) {
                $db->rollBack();
                $this->container->get('flash')->addMessage('error', 'Database failure during update: ' . $e->getMessage());
                return $response->withHeader('Location', '/application/update/'.$applicationId)->withStatus(302);
            }

            unset($_SESSION['applications_to_update']);
            $this->container->get('flash')->addMessage('success', 'Application ' . $domainName . ' has been updated successfully on ' . $update);
            return $response->withHeader('Location', '/application/update/'.$applicationId)->withStatus(302);
        }
    }

    private function canModifyApplication($db, int $id): bool
    {
        $owner = $db->selectValue('SELECT clid FROM application WHERE id = ?', [$id]);
        if (!$owner) {
            return false;
        }
        if ((int) ($_SESSION['auth_roles'] ?? -1) !== 0
            && !$db->selectValue('SELECT 1 FROM registrar_users WHERE user_id = ? AND registrar_id = ?',
                [$_SESSION['auth_user_id'], $owner])) {
            return false;
        }

        // Match the update form's status restrictions, including for administrators.
        $statuses = $db->select('SELECT status FROM application_status WHERE domain_id = ?', [$id]);
        foreach ($statuses as $row) {
            if (str_ends_with($row['status'], 'serverUpdateProhibited') || str_starts_with($row['status'], 'pendingTransfer')) {
                return false;
            }
        }
        return true;
    }

    public function applicationDeleteHost(Request $request, Response $response)
    {
        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/applications')->withStatus(302);
        }

        $db = $this->container->get('db');
        $data = $request->getParsedBody();
        $domain_id = filter_var($data['domain_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$domain_id || !$this->canModifyApplication($db, $domain_id)) {
            return new \Nyholm\Psr7\Response(403, ['Content-Type' => 'application/json'],
                json_encode(['success' => false, 'error' => 'You are not allowed to modify this application.']));
        }
 
        if (!empty($data['nameserver'])) {
            $host_id = $db->selectValue('SELECT id FROM host WHERE name = ?', [$data['nameserver']]);
            $applicationId = $db->selectValue('SELECT id FROM application WHERE id = ?',
                    [ $domain_id ]);
            $db->delete(
                'application_host_map',
                [
                    'host_id' => $host_id,
                    'domain_id' => $domain_id
                ]
            );
            
            $this->container->get('flash')->addMessage('success', 'Host ' . $data['nameserver'] . ' has been removed from application successfully');

            $jsonData = json_encode([
                'success' => true,
                'redirect' => '/application/update/'.$applicationId
            ]);

            $response = new \Nyholm\Psr7\Response(
                200, // Status code
                ['Content-Type' => 'application/json'], // Headers
                $jsonData // Body
            );

            return $response;
        } else {
            $jsonData = json_encode([
                'success' => false,
                'error' => 'An error occurred while processing your request.'
            ]);

            return new \Nyholm\Psr7\Response(
                400,
                ['Content-Type' => 'application/json'],
                $jsonData
            );
        }
    }

    public function approveApplication(Request $request, Response $response, $args)
    {
        if ($_SESSION["auth_roles"] != 0) {
            $this->container->get('flash')->addMessage('error', 'Only registry administrators can perform this action.');
            return $response->withHeader('Location', '/applications')->withStatus(302);
        }

       // if ($request->getMethod() === 'POST') {
            $db = $this->container->get('db');
            $secureAuthInfoTransfer = isSecureAuthInfoTransferEnabled($db);
            // Get the current URI
            $uri = $request->getUri()->getPath();
        
            if ($args) {
                $args = strtolower(trim($args));

                if (!ctype_digit($args)) {
                    $this->container->get('flash')->addMessage('error', 'Invalid domain name format');
                    return $response->withHeader('Location', '/applications')->withStatus(302);
                }
            
                $domain = $db->selectRow('SELECT id, name, clid, registrant, authinfo, phase_type, phase_name, application_id FROM application WHERE id = ?',
                [ $args ]);
                if (!$domain) {
                    return $response->withHeader('Location', '/applications')->withStatus(302);
                }
                
                $domain_status = $db->selectRow("SELECT status FROM application_status WHERE domain_id = ? AND status IN ('rejected', 'invalid')",
                [ $domain['id'] ]);

                if ($domain_status) {
                    $this->container->get('flash')->addMessage('error', 'Application can not be modified, as it has been already processed.');
                    return $response->withHeader('Location', '/applications')->withStatus(302);
                }
            
                $domainName = $domain['name'];
                $application_id = $domain['id'];
                $registrant_id = $domain['registrant'];
                $authinfo = $domain['authinfo'];
                $registrar_id_domain = $domain['clid'];

                $domain_already_exist = $db->selectValue(
                    'SELECT id FROM domain WHERE name = ? LIMIT 1',
                    [$domainName]
                );

                if ($domain_already_exist) {
                    $this->container->get('flash')->addMessage('error', 'Error creating application: Domain name already active');
                    return $response->withHeader('Location', '/domains')->withStatus(302);
                }

                $parts = extractDomainAndTLD($domainName, $db);
                $label = $parts['domain'];
                $domain_extension = '.' . strtoupper($parts['tld']);

                $tld_id = $db->selectValue(
                    "SELECT id FROM domain_tld WHERE UPPER(tld) = ?",
                    [$domain_extension]
                );
                
                $result = $db->selectRow('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);

                if ($_SESSION["auth_roles"] != 0) {
                    $clid = $result['registrar_id'];
                } else {
                    $clid = $registrar_id_domain;
                }

                $result = $db->selectRow('SELECT accountBalance AS "accountBalance", creditLimit AS "creditLimit", currency FROM registrar WHERE id = ?', [$clid]);

                $registrar_balance = $result['accountBalance'];
                $creditLimit = $result['creditLimit'];
                $currency = $result['currency'];

                $date_add = 12;

                $returnValue = getDomainPrice($db, $domainName, $tld_id, $date_add, 'create', $clid, $currency);
                $price = $returnValue['price'];

                if (!isset($price) || ($returnValue['type'] ?? 'not_found') === 'not_found') {
                    $this->container->get('flash')->addMessage('error', 'Error creating domain: The price, period and currency for such TLD are not declared');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }

                if (($registrar_balance + $creditLimit) < $price) {
                    $this->container->get('flash')->addMessage('error', 'Error creating domain: Low credit: minimum threshold reached');
                    return $response->withHeader('Location', '/application/create')->withStatus(302);
                }

                try {
                    $db->beginTransaction();

                    $db->update(
                        'application_status',
                        [
                            'status' => 'allocated'
                        ],
                        [
                            'domain_id' => $domain['id']
                        ]
                    );

                    $currentDateTime = new \DateTime();
                    $crdate = $currentDateTime->format('Y-m-d H:i:s.v'); // Current timestamp

                    $currentDateTime = new \DateTime();
                    $currentDateTime->modify("+$date_add months");
                    $exdate = $currentDateTime->format('Y-m-d H:i:s.v'); // Expiry timestamp after $date_add months

                    $db->insert('domain', [
                        'name' => $domainName,
                        'tldid' => $tld_id,
                        'registrant' => $registrant_id,
                        'crdate' => $crdate,
                        'exdate' => $exdate,
                        'lastupdate' => null,
                        'clid' => $clid,
                        'crid' => $clid,
                        'upid' => null,
                        'trdate' => null,
                        'trstatus' => null,
                        'reid' => null,
                        'redate' => null,
                        'acid' => null,
                        'acdate' => null,
                        'rgpstatus' => 'addPeriod',
                        'addperiod' => $date_add
                    ]);
                    $domain_id = $db->getlastInsertId(envi('DB_DRIVER') === 'pgsql' ? 'domain_id_seq' : null);

                    if ($secureAuthInfoTransfer) {
                        if ($authinfo !== null && $authinfo !== '') {
                            $db->insert(
                                envi('DB_DRIVER') === 'pgsql' ? 'domain_authinfo' : 'domain_authInfo',
                                [
                                    'domain_id' => $domain_id,
                                    'authtype' => 'pw',
                                    'authinfo' => preg_match('/^sha256\$[0-9a-f]{32}\$[0-9a-f]{64}$/D', $authinfo) === 1
                                        ? $authinfo
                                        : hashAuthInfo($authinfo)
                                ]
                            );
                        }
                    } else {
                        $db->insert(
                            envi('DB_DRIVER') === 'pgsql' ? 'domain_authinfo' : 'domain_authInfo',
                            [
                                'domain_id' => $domain_id,
                                'authtype' => 'pw',
                                'authinfo' => $authinfo
                            ]
                        );
                    }

                    if (!debitRegistrarBalance($db, (int)$clid, $price)) {
                        throw new \RuntimeException('Low credit: minimum threshold reached');
                    }

                    $row = $db->selectRow(
                        'SELECT crdate, exdate FROM domain WHERE name = ? LIMIT 1',
                        [$domainName]
                    );
                    $from = $row['crdate'];
                    $to = $row['exdate'];

                    $currentDateTime = new \DateTime();
                    $stdate = $currentDateTime->format('Y-m-d H:i:s.v');
                    $db->insert(
                        'statement',
                        [
                            'registrar_id' => $clid,
                            'date' => $stdate,
                            'command' => 'create',
                            'domain_name' => $domainName,
                            'length_in_months' => $date_add,
                            'fromS' => $from,
                            'toS' => $to,
                            'amount' => $price
                        ]
                    );
                    
                    $statementId = $db->getlastInsertId(envi('DB_DRIVER') === 'pgsql' ? 'statement_id_seq' : null);
                    $reference = "$domain_id:$currency:$statementId";
                    $db->exec(
                        "INSERT INTO payment_history (registrar_id, date, description, amount, gateway, gateway_reference)
                         VALUES (?, CURRENT_TIMESTAMP(3), ?, ?, 'domain_charge', ?)",
                        [$clid, "create domain $domainName for period $date_add MONTH", -$price, $reference]
                    );

                    $host_map_id = $db->select(
                        'SELECT host_id FROM application_host_map WHERE domain_id = ?',
                        [$application_id]
                    ) ?? [];

                    foreach ($host_map_id as $item) {
                        // Insert into domain_host_map for each host_id
                        $db->insert(
                            'domain_host_map',
                            [
                                'domain_id' => $domain_id,
                                'host_id' => $item['host_id']
                            ]
                        );
                    }
                    
                    $contact_map_id = $db->select(
                        'SELECT contact_id, type FROM application_contact_map WHERE domain_id = ?',
                        [$application_id]
                    ) ?? [];

                    foreach ($contact_map_id as $item) {
                        // Insert into domain_contact_map for each contact_id
                        $db->insert(
                            'domain_contact_map',
                            [
                                'domain_id' => $domain_id,
                                'contact_id' => $item['contact_id'],
                                'type' => $item['type']
                            ]
                        );
                    }

                    $result = $db->selectRow(
                        'SELECT crdate,exdate FROM domain WHERE name = ? LIMIT 1',
                        [$domainName]
                    );
                    $crdate = $result['crdate'];
                    $exdate = $result['exdate'];

                    $db->exec(envi('DB_DRIVER') === 'pgsql'
                        ? 'INSERT INTO statistics (date) VALUES(CURRENT_DATE) ON CONFLICT (date) DO NOTHING'
                        : 'INSERT IGNORE INTO statistics (date) VALUES(CURRENT_DATE)');

                    $db->exec(
                        'UPDATE statistics SET created_domains = created_domains + 1 WHERE date = CURRENT_DATE'
                    );
                    
                    $db->insert('error_log', [
                        'channel' => 'applications',
                        'level' => 250,
                        'level_name' => 'NOTICE',
                        'message' => "User {$_SESSION['auth_user_id']} from registrar {$clid} approved the domain application: {$domainName}",
                        'context' => json_encode([
                            'domain_name' => $domainName,
                            'user_id' => $_SESSION['auth_user_id'],
                            'registrar' => $clid,
                            'status' => 'approved'
                        ]),
                        'extra' => json_encode([
                            'received_on' => date('Y-m-d H:i:s'),
                            'read_on' => null,
                            'is_read' => false,
                            'message_type' => 'application_approval'
                        ])
                    ]);

                    // RFC 8334: final application decisions are EPP poll notifications.
                    $db->exec(
                        'INSERT INTO poll (registrar_id, qdate, msg_type, msg) VALUES (?, CURRENT_TIMESTAMP(3), ?, ?)',
                        [$domain['clid'], 'launchFinal', json_encode([
                            'name' => $domainName,
                            'phase' => $domain['phase_type'],
                            'phaseName' => $domain['phase_name'],
                            'applicationID' => $domain['application_id'],
                            'status' => 'allocated',
                        ], JSON_THROW_ON_ERROR)]
                    );
                    $db->commit();

                    $this->container->get('flash')->addMessage('success', 'Domain ' . $domainName . ' has been created successfully on ' . $crdate);
                    return $response->withHeader('Location', '/domains')->withStatus(302);
                } catch (\Throwable $e) {
                    if ($db->isTransactionActive()) {
                        $db->rollBack();
                    }
                    $this->container->get('flash')->addMessage('error', 'Database failure: ' . $e->getMessage());
                    return $response->withHeader('Location', '/applications')->withStatus(302);
                }

            } else {
                // Redirect to the applications view
                return $response->withHeader('Location', '/applications')->withStatus(302);
            }
        
        //}
    }
    
    public function rejectApplication(Request $request, Response $response, $args)
    {
        if ($_SESSION["auth_roles"] != 0) {
            $this->container->get('flash')->addMessage('error', 'Only registry administrators can perform this action.');
            return $response->withHeader('Location', '/applications')->withStatus(302);
        }

       // if ($request->getMethod() === 'POST') {
            $db = $this->container->get('db');
            // Get the current URI
            $uri = $request->getUri()->getPath();
        
            if ($args) {
                $args = strtolower(trim($args));

                if (!ctype_digit($args)) {
                    $this->container->get('flash')->addMessage('error', 'Invalid domain name format');
                    return $response->withHeader('Location', '/applications')->withStatus(302);
                }
            
                $domain = $db->selectRow('SELECT id, name, clid, phase_type, phase_name, application_id FROM application WHERE id = ?',
                [ $args ]);
                if (!$domain) {
                    return $response->withHeader('Location', '/applications')->withStatus(302);
                }
            
                $domainName = $domain['name'];
                $domain_id = $domain['id'];
                if ($db->selectValue("SELECT 1 FROM application_status WHERE domain_id = ? AND status IN ('allocated', 'rejected') LIMIT 1", [$domain_id])) {
                    $this->container->get('flash')->addMessage('error', 'Application already finalized');
                    return $response->withHeader('Location', '/applications')->withStatus(302);
                }

                $parts = extractDomainAndTLD($domainName, $db);
                $label = $parts['domain'];
                $domain_extension = $parts['tld'];

                $result = $db->select('SELECT id, tld FROM domain_tld');
                foreach ($result as $row) {
                    if ('.' . strtoupper($domain_extension) === strtoupper($row['tld'])) {
                        $tld_id = $row['id'];
                        break;
                    }
                }
                
                $result = $db->selectRow('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);

                if ($_SESSION["auth_roles"] != 0) {
                    $clid = $result['registrar_id'];
                } else {
                    $clid = $domain['clid'];
                }

                try {
                    $db->beginTransaction();
                        
                    $db->update(
                        'application_status',
                        [
                            'status' => 'rejected'
                        ],
                        [
                            'domain_id' => $domain_id
                        ]
                    );

                    $db->insert('error_log', [
                        'channel' => 'applications',
                        'level' => 250,
                        'level_name' => 'NOTICE',
                        'message' => "User {$_SESSION['auth_user_id']} from registrar {$clid} rejected the domain application: {$domainName}",
                        'context' => json_encode([
                            'domain_name' => $domainName,
                            'user_id' => $_SESSION['auth_user_id'],
                            'registrar' => $clid,
                            'status' => 'rejected'
                        ]),
                        'extra' => json_encode([
                            'received_on' => date('Y-m-d H:i:s'),
                            'read_on' => null,
                            'is_read' => false,
                            'message_type' => 'application_rejection'
                        ])
                    ]);

                    $db->exec(
                        'INSERT INTO poll (registrar_id, qdate, msg_type, msg) VALUES (?, CURRENT_TIMESTAMP(3), ?, ?)',
                        [$domain['clid'], 'launchFinal', json_encode([
                            'name' => $domainName,
                            'phase' => $domain['phase_type'],
                            'phaseName' => $domain['phase_name'],
                            'applicationID' => $domain['application_id'],
                            'status' => 'rejected',
                        ], JSON_THROW_ON_ERROR)]
                    );
                    $db->commit();
                } catch (Exception $e) {
                    $db->rollBack();
                    $this->container->get('flash')->addMessage('error', 'Database failure: ' . $e->getMessage());
                    return $response->withHeader('Location', '/applications')->withStatus(302);
                }
                    
                $this->container->get('flash')->addMessage('success', 'Application ' . $domainName . ' rejected successfully');
                return $response->withHeader('Location', '/applications')->withStatus(302);
            } else {
                // Redirect to the applications view
                return $response->withHeader('Location', '/applications')->withStatus(302);
            }
        
        //}
    }

    public function deleteApplication(Request $request, Response $response, $args)
    {
        if (!currentUserHasAnyRole([0, 4])) {
            return $response->withHeader('Location', '/applications')->withStatus(302);
        }

       // if ($request->getMethod() === 'POST') {
            $db = $this->container->get('db');
            // Get the current URI
            $uri = $request->getUri()->getPath();
        
            if ($args) {
                $args = strtolower(trim($args));

                if (!ctype_digit($args)) {
                    $this->container->get('flash')->addMessage('error', 'Invalid domain name format');
                    return $response->withHeader('Location', '/applications')->withStatus(302);
                }

                $domain = $db->selectRow('SELECT id, clid, name FROM application WHERE id = ?',
                [ $args ]);
                if (!$domain) {
                    return $response->withHeader('Location', '/applications')->withStatus(302);
                }
            
                $domainName = $domain['name'];
                $domain_id = $domain['id'];
                $registrar_id_domain = $domain['clid'];

                $parts = extractDomainAndTLD($domainName, $db);
                $label = $parts['domain'];
                $domain_extension = $parts['tld'];
                
                if ($_SESSION["auth_roles"] != 0) {
                    $clid = $db->selectValue('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);
                    if ($registrar_id_domain != $clid) {
                        return $response->withHeader('Location', '/applications')->withStatus(302);
                    }
                }

                $result = $db->select('SELECT id, tld FROM domain_tld');
                foreach ($result as $row) {
                    if ('.' . strtoupper($domain_extension) === strtoupper($row['tld'])) {
                        $tld_id = $row['id'];
                        break;
                    }
                }
                
                $result = $db->selectRow('SELECT registrar_id FROM registrar_users WHERE user_id = ?', [$_SESSION['auth_user_id']]);

                if ($_SESSION["auth_roles"] != 0) {
                    $clid = $result['registrar_id'];
                } else {
                    $clid = $registrar_id_domain;
                }

                try {
                    $db->beginTransaction();

                    // Delete domain related records
                    $db->delete(
                        'application_contact_map',
                        [
                            'domain_id' => $domain_id
                        ]
                    );
                    $db->delete(
                        'application_host_map',
                        [
                            'domain_id' => $domain_id
                        ]
                    );
                    $db->delete(
                        'application_status',
                        [
                            'domain_id' => $domain_id
                        ]
                    );
                    $db->delete(
                        'application',
                        [
                            'id' => $domain_id
                        ]
                    );

                    $db->insert('error_log', [
                        'channel' => 'applications',
                        'level' => 250, // NOTICE level
                        'level_name' => 'NOTICE',
                        'message' => "User {$_SESSION['auth_user_id']} from registrar {$clid} deleted the domain application: {$domainName}",
                        'context' => json_encode([
                            'domain_name' => $domainName,
                            'user_id' => $_SESSION['auth_user_id'],
                            'registrar' => $clid,
                            'status' => 'deleted'
                        ]),
                        'extra' => json_encode([
                            'received_on' => date('Y-m-d H:i:s'),
                            'read_on' => null,
                            'is_read' => false,
                            'message_type' => 'application_deletion'
                        ])
                    ]);

                    $db->commit();
                } catch (Exception $e) {
                    $db->rollBack();
                    $this->container->get('flash')->addMessage('error', 'Database failure: ' . $e->getMessage());
                    return $response->withHeader('Location', '/applications')->withStatus(302);
                }
                    
                $this->container->get('flash')->addMessage('success', 'Application ' . $domainName . ' deleted successfully');
                return $response->withHeader('Location', '/applications')->withStatus(302);
            } else {
                // Redirect to the applications view
                return $response->withHeader('Location', '/applications')->withStatus(302);
            }
        
        //}
    }

}
