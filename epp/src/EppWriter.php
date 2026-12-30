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

namespace EPP;

use XMLWriter;

class EppWriter {

    // Properties
    private $command_handler_map = [
        'greeting' => '_greeting',
        'login' => '_common',
        'logout' => '_common',
        'check_contact' => '_check_contact',
        'info_contact' => '_info_contact',
        'transfer_contact' => '_transfer_contact',
        'create_contact' => '_create_contact',
        'delete_contact' => '_common',
        'update_contact' => '_common',
        'check_domain' => '_check_domain',
        'create_domain' => '_create_domain',
        'delete_domain' => '_common',
        'info_domain' => '_info_domain',
        'renew_domain' => '_renew_domain',
        'transfer_domain' => '_transfer_domain',
        'update_domain' => '_common',
        'check_host' => '_check_host',
        'create_host' => '_create_host',
        'delete_host' => '_common',
        'info_host' => '_info_host',
        'info_balance' => '_info_balance',
        'info_maintenance' => '_info_maintenance',
        'update_host' => '_common',
        'poll' => '_poll',
        'error' => '_common',
        'unknown' => '_common',
    ];

    // Methods
    public function epp_writer($resp) {
        global $c;
        $language = ($c['epp_lang'] ?? 'en-US') === 'fr-FR' ? 'fr-FR' : 'en-US';
        $resp['lang'] = ($resp['command'] ?? '') === 'greeting'
            ? ($language === 'fr-FR' ? 'fr' : 'en')
            : $language;

        $writer = new XMLWriter();
        $writer->openMemory();
        $writer->setIndent(true);
        $writer->setIndentString('    ');
        $writer->startDocument('1.0', 'UTF-8', 'no');
        $writer->startElement('epp');
        $writer->writeAttribute('xmlns', 'urn:ietf:params:xml:ns:epp-1.0');
        $writer->writeAttribute('xmlns:xsi', 'http://www.w3.org/2001/XMLSchema-instance');
        $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:epp-1.0 epp-1.0.xsd');

        // Dynamic method call based on the command
        $handler = $this->command_handler_map[$resp['command']] ?? '_common';
        if (!method_exists($this, $handler)) {
            $handler = '_common';
        }
        $this->$handler($writer, $resp);

        $writer->endElement();  // Ending the 'epp' tag
        $writer->endDocument();
        return $writer->outputMemory();
    }
    
    private function epp_result_totext($code, $lang = 'en-US') {
        $resultTexts = [
            1000 => [
                'code' => 'EPP_RS_SUCCESS',
                'en-US' => 'Command completed successfully',
                'fr-FR' => "Commande exécutée avec succès"
            ],
            1001 => [
                'code' => 'EPP_RS_PENDING',
                'en-US' => 'Command completed successfully; action pending',
                'fr-FR' => "Commande exécutée avec succès ; action en attente"
            ],
            1300 => [
                'code' => 'EPP_RS_NOMSG',
                'en-US' => 'Command completed successfully; no messages',
                'fr-FR' => "Commande exécutée avec succès ; aucun message"
            ],
            1301 => [
                'code' => 'EPP_RS_ACK',
                'en-US' => 'Command completed successfully; ack to dequeue',
                'fr-FR' => "Commande exécutée avec succès ; accusé de réception pour retirer le message de la file d'attente"
            ],
            1500 => [
                'code' => 'EPP_RS_END',
                'en-US' => 'Command completed successfully; ending session',
                'fr-FR' => "Commande exécutée avec succès ; fermeture de la session"
            ],
            2000 => [
                'code' => 'EPP_RF_UNKCMD',
                'en-US' => 'Unknown command',
                'fr-FR' => "Commande inconnue"
            ],
            2001 => [
                'code' => 'EPP_RF_SYNTAX',
                'en-US' => 'Command syntax error',
                'fr-FR' => "Erreur de syntaxe de la commande"
            ],
            2002 => [
                'code' => 'EPP_RF_CMDUSE',
                'en-US' => 'Command use error',
                'fr-FR' => "Erreur d'utilisation de la commande"
            ],
            2003 => [
                'code' => 'EPP_RF_PARAM',
                'en-US' => 'Required parameter missing',
                'fr-FR' => "Paramètre obligatoire manquant"
            ],
            2004 => [
                'code' => 'EPP_RF_VALRANGE',
                'en-US' => 'Parameter value range error',
                'fr-FR' => "Valeur du paramètre hors limites"
            ],
            2005 => [
                'code' => 'EPP_RF_VALSYNTAX',
                'en-US' => 'Parameter value syntax error',
                'fr-FR' => "Erreur de syntaxe de la valeur du paramètre"
            ],
            2100 => [
                'code' => 'EPP_RF_PROTVERS',
                'en-US' => 'Unimplemented protocol version',
                'fr-FR' => "Version du protocole non prise en charge"
            ],
            2101 => [
                'code' => 'EPP_RF_UNIMPCMD',
                'en-US' => 'Unimplemented command',
                'fr-FR' => "Commande non prise en charge"
            ],
            2102 => [
                'code' => 'EPP_RF_UNIMPOPT',
                'en-US' => 'Unimplemented option',
                'fr-FR' => "Option non prise en charge"
            ],
            2103 => [
                'code' => 'EPP_RF_UNIMPEXT',
                'en-US' => 'Unimplemented extension',
                'fr-FR' => "Extension non prise en charge"
            ],
            2104 => [
                'code' => 'EPP_RF_BILLING',
                'en-US' => 'Billing failure',
                'fr-FR' => "Échec de la facturation"
            ],
            2105 => [
                'code' => 'EPP_RF_NORENEW',
                'en-US' => 'Object is not eligible for renewal',
                'fr-FR' => "Objet non éligible au renouvellement"
            ],
            2106 => [
                'code' => 'EPP_RF_NOTRANSFER',
                'en-US' => 'Object is not eligible for transfer',
                'fr-FR' => "Objet non éligible au transfert"
            ],
            2200 => [
                'code' => 'EPP_RF_AUTHENTICATION',
                'en-US' => 'Authentication error',
                'fr-FR' => "Erreur d'authentification"
            ],
            2201 => [
                'code' => 'EPP_RF_AUTHORIZATION',
                'en-US' => 'Authorization error',
                'fr-FR' => "Erreur d'autorisation"
            ],
            2202 => [
                'code' => 'EPP_RF_INVAUTHOR',
                'en-US' => 'Invalid authorization information',
                'fr-FR' => "Informations d'autorisation invalides"
            ],
            2300 => [
                'code' => 'EPP_RF_PENDINGTRANSFER',
                'en-US' => 'Object pending transfer',
                'fr-FR' => "Transfert de l'objet en attente"
            ],
            2301 => [
                'code' => 'EPP_RF_NOTPENDINGTRANSFER',
                'en-US' => 'Object not pending transfer',
                'fr-FR' => "Aucun transfert en attente pour cet objet"
            ],
            2302 => [
                'code' => 'EPP_RF_EXISTS',
                'en-US' => 'Object exists',
                'fr-FR' => "L'objet existe déjà"
            ],
            2303 => [
                'code' => 'EPP_RF_NOTEXISTS',
                'en-US' => 'Object does not exist',
                'fr-FR' => "L'objet n'existe pas"
            ],
            2304 => [
                'code' => 'EPP_RF_STATUS',
                'en-US' => 'Object status prohibits operation',
                'fr-FR' => "L'état de l'objet interdit cette opération"
            ],
            2305 => [
                'code' => 'EPP_RF_INUSE',
                'en-US' => 'Object association prohibits operation',
                'fr-FR' => "Les associations de l'objet empêchent cette opération"
            ],
            2306 => [
                'code' => 'EPP_RF_POLICYPARAM',
                'en-US' => 'Parameter value policy error',
                'fr-FR' => "Valeur du paramètre non conforme à la politique"
            ],
            2307 => [
                'code' => 'EPP_RF_UNIMPLSERVICE',
                'en-US' => 'Unimplemented object service',
                'fr-FR' => "Service de gestion de l'objet non pris en charge"
            ],
            2308 => [
                'code' => 'EPP_RF_DATAMGT',
                'en-US' => 'Data management policy violation',
                'fr-FR' => "Violation de la politique de gestion des données"
            ],
            2400 => [
                'code' => 'EPP_RF_FAIL',
                'en-US' => 'Command failed',
                'fr-FR' => "Échec de la commande"
            ],
            2500 => [
                'code' => 'EPP_RF_CLOSING',
                'en-US' => 'Command failed; server closing connection',
                'fr-FR' => "Échec de la commande ; fermeture de la connexion par le serveur"
            ],
            2501 => [
                'code' => 'EPP_RF_AUTHCLOSING',
                'en-US' => 'Authentication error; server closing connection',
                'fr-FR' => "Erreur d'authentification ; fermeture de la connexion par le serveur"
            ],
            2502 => [
                'code' => 'EPP_RF_SESSIONLIMIT',
                'en-US' => 'Session limit exceeded; server closing connection',
                'fr-FR' => "Limite de sessions dépassée ; fermeture de la connexion par le serveur"
            ]
        ];

        if (isset($resultTexts[$code][$lang])) {
            return $resultTexts[$code][$lang];
        }

        // Fallback to English if the specified language text doesn't exist
        if (isset($resultTexts[$code]['en-US'])) {
            return $resultTexts[$code]['en-US'];
        }

        // Return a default message if the code is not found
        return 'Unknown response code';
    }
    
    private function epp_success($resultCode) {
        // Typically, EPP result codes for successful commands are in the range of 1000-1999.
        // But you might need to adjust this range based on your specific EPP server responses.
        return $resultCode >= 1000 && $resultCode <= 1999;
    }

    private function _greeting($writer, $resp) {
        $writer->startElement('greeting');
    
        // Server ID and Server Date
        $writer->writeElement('svID', $resp['svID']);
        $writer->writeElement('svDate', $resp['svDate']);
    
        // Services
        $writer->startElement('svcMenu');
        $writer->writeElement('version', $resp['version']);

        // Check if 'lang' is an array and handle accordingly
        if (is_array($resp['lang'])) {
            foreach ($resp['lang'] as $language) {
                $writer->writeElement('lang', $language);
            }
        } else {
            $writer->writeElement('lang', $resp['lang']);
        }

        foreach ($resp['services'] as $service) {
            $writer->writeElement('objURI', $service);
        }

        // Optional extensions
        if (isset($resp['extensions'])) {
            $writer->startElement('svcExtension');
            foreach ($resp['extensions'] as $extension) {
                $writer->writeElement('extURI', $extension);
            }
            $writer->endElement();  // End of 'svcExtension'
        }

        $writer->endElement();  // End of 'svcMenu'

        // Optional Data Collection Policy (dcp)
        if (isset($resp['dcp'])) {
            $writer->startElement('dcp');

            // Handle the access element
            if (isset($resp['dcp']['access'])) {
                $writer->startElement('access');
                foreach ($resp['dcp']['access'] as $accessType) {
                    $writer->startElement($accessType);
                    $writer->endElement();
                }
                $writer->endElement();  // End of 'access'
            }

            // Handle the statement element
            if (isset($resp['dcp']['statement'])) {
                $writer->startElement('statement');

                // Handle purpose
                if (isset($resp['dcp']['statement']['purpose'])) {
                    $writer->startElement('purpose');
                    foreach ($resp['dcp']['statement']['purpose'] as $purposeType) {
                        $writer->startElement($purposeType);
                        $writer->endElement();
                    }
                    $writer->endElement();  // End of 'purpose'
                }

                // Handle recipient
                if (isset($resp['dcp']['statement']['recipient'])) {
                    $writer->startElement('recipient');
                    foreach ($resp['dcp']['statement']['recipient'] as $recipientType) {
                        $writer->startElement($recipientType);
                        $writer->endElement();
                    }
                    $writer->endElement();  // End of 'recipient'
                }

                // Handle retention
                if (isset($resp['dcp']['statement']['retention'])) {
                    $writer->startElement('retention');
                    foreach ($resp['dcp']['statement']['retention'] as $retentionType) {
                        $writer->startElement($retentionType);
                        $writer->endElement();
                    }
                    $writer->endElement();  // End of 'retention'
                }

                $writer->endElement();  // End of 'statement'
            }

            $writer->endElement();  // End of 'dcp'
        }
    
        $writer->endElement();  // End of 'greeting'
    }

    private function _preamble($writer, $resp) {
        $lang = 'en-US';
        if (isset($resp['lang'])) {
            $lang = $resp['lang'];
        }

        $code = $resp['resultCode'];

        $writer->startElement('response');
            $writer->startElement('result');
            $writer->writeAttribute('code', $code);

            $msg = $this->epp_result_totext($code, $lang);
            if (isset($resp['human_readable_message'])) {
                $msg .= ' : ' . $resp['human_readable_message'];
            }

            $writer->startElement('msg');
            $writer->writeAttribute('lang', $lang);
            $writer->text($msg);
            $writer->endElement(); // msg

            if (isset($resp['optionalValue'])) {
                $writer->startElement('value');
                if (isset($resp['xmlns_obj']) && isset($resp['xmlns_obj_value'])) {
                    $writer->writeAttribute($resp['xmlns_obj'], $resp['xmlns_obj_value']);
                }
                if (isset($resp['obj_elem']) && isset($resp['obj_elem_value'])) {
                    $writer->writeElement($resp['obj_elem'], $resp['obj_elem_value']);
                }
                $writer->endElement();  // End of 'value'
            }

            if (!empty($resp['unhandled_maintenance'])) {
                // RFC 9038: return an unnegotiated maintenance poll in extValue.
                $writer->startElement('extValue');
                $writer->startElement('value');
                $writer->startElement('maint:infData');
                $writer->writeAttribute('xmlns:maint', 'urn:ietf:params:xml:ns:epp:maintenance-1.0');
                $this->_maintenanceItem($writer, $resp['maintenance']);
                $writer->endElement(); // maint:infData
                $writer->endElement(); // value
                $writer->writeElement('reason', 'urn:ietf:params:xml:ns:epp:maintenance-1.0 not in login services');
                $writer->endElement(); // extValue
            }

            if (!empty($resp['unhandled_balance']) && isset($resp['balance'])) {
                // RFC 9038 section 3.1: unnegotiated object data belongs in
                // result/extValue/value, without a response/resData element.
                $writer->startElement('extValue');
                $writer->startElement('value');
                $this->_balanceInfData($writer, $resp['balance'], false);
                $writer->endElement(); // value
                $writer->writeElement('reason', 'urn:ietf:params:xml:ns:epp:balance-0.4 not in login services');
                $writer->endElement(); // extValue
            }

            $writer->endElement();  // End of 'result'
    }

    private function _postamble($writer, $resp) {
        if (!empty($resp['loginSec_newPW_error'])) {
            $writer->startElement('extension');
            $writer->startElement('loginSec:loginSecData');
            $writer->writeAttribute('xmlns:loginSec', 'urn:ietf:params:xml:ns:epp:loginSec-1.0');
            $writer->startElement('loginSec:event');
            $writer->writeAttribute('type', 'newPW');
            $writer->writeAttribute('level', 'error');
            $writer->text('Invalid new password');
            $writer->endElement();
            $writer->endElement();
            $writer->endElement();
        }
        if (isset($resp['clTRID']) || isset($resp['svTRID'])) {
            $writer->startElement('trID');
            if (isset($resp['clTRID']) && $resp['clTRID'] !== '') {
                $writer->writeElement('clTRID', $resp['clTRID']);
            }
            if (isset($resp['svTRID']) && $resp['svTRID'] !== '') {
                $writer->writeElement('svTRID', $resp['svTRID']);
            }
            $writer->endElement();  // End of 'trID'
        }
        $writer->endElement();  // End of 'response'
    }

    private function _common($writer, $resp) {
        $this->_preamble($writer, $resp);
        if (!empty($resp['rgp_restore_requested'])) {
            $writer->startElement('extension');
            $writer->startElement('rgp:upData');
            $writer->writeAttribute('xmlns:rgp', 'urn:ietf:params:xml:ns:rgp-1.0');
            $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:rgp-1.0 rgp-1.0.xsd');
            $writer->startElement('rgp:rgpStatus');
            $writer->writeAttribute('s', 'pendingRestore');
            $writer->endElement();
            $writer->endElement();
            $writer->endElement();
        }
        $this->_postamble($writer, $resp);
    }

    private function _poll($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($resp['resultCode'] == 1000) {
            $writer->startElement('msgQ');
            $writer->writeAttribute('count', $resp['count']);
            $writer->writeAttribute('id', $resp['id']);
            $writer->endElement();  // End of 'msgQ'
        }
        elseif ($resp['resultCode'] == 1301) {
            $writer->startElement('msgQ');
            $writer->writeAttribute('count', $resp['count']);
            $writer->writeAttribute('id', $resp['id']);
            $writer->writeElement('qDate', $resp['qDate']);
            $writer->startElement('msg');
            if (!empty($resp['lang'])) { // Check if lang is provided and not empty
                $writer->writeAttribute('lang', $resp['lang']);
            }
            $writer->text($resp['msg']);
            $writer->endElement(); // End of 'msg'
            $writer->endElement();  // End of 'msgQ'
            if ($resp['poll_msg_type'] === 'lowBalance' && isset($resp['balance']) && empty($resp['unhandled_balance'])) {
                $this->_balanceInfData($writer, $resp['balance']);
            } elseif ($resp['poll_msg_type'] === 'domainTransfer') {
                $writer->startElement('resData');
                    $writer->startElement('domain:trnData');
                    $writer->writeAttribute('xmlns:domain', 'urn:ietf:params:xml:ns:domain-1.0');
                    $writer->writeElement('domain:name', $resp['name']);
                    $writer->writeElement('domain:trStatus', $resp['obj_trStatus']);
                    $writer->writeElement('domain:reID', $resp['obj_reID']);
                    $writer->writeElement('domain:reDate', $resp['obj_reDate']);
                    $writer->writeElement('domain:acID', $resp['obj_acID']);
                    $writer->writeElement('domain:acDate', $resp['obj_acDate']);
                    if (isset($resp['obj_exDate'])) {
                        $writer->writeElement('domain:exDate', $resp['obj_exDate']);
                    }
                    $writer->endElement();  // End of 'domain:trnData'
                $writer->endElement();  // End of 'resData'
            } elseif ($resp['poll_msg_type'] === 'launchFinal') {
                $launch = $resp['launch'];
                $writer->startElement('resData');
                $writer->startElement('domain:panData');
                $writer->writeAttribute('xmlns:domain', 'urn:ietf:params:xml:ns:domain-1.0');
                $writer->startElement('domain:name');
                $writer->writeAttribute('paResult', $launch['status'] === 'allocated' ? '1' : '0');
                $writer->text($launch['name']);
                $writer->endElement();
                $writer->startElement('domain:paTRID');
                if (!empty($resp['pa_clTRID'])) {
                    $writer->writeElement('clTRID', $resp['pa_clTRID']);
                }
                $writer->writeElement('svTRID', $resp['pa_svTRID']);
                $writer->endElement();
                $writer->writeElement('domain:paDate', $resp['qDate']);
                $writer->endElement(); // domain:panData
                $writer->endElement(); // resData
                $writer->startElement('extension');
                $writer->startElement('launch:infData');
                $writer->writeAttribute('xmlns:launch', 'urn:ietf:params:xml:ns:launch-1.0');
                $writer->startElement('launch:phase');
                if (!empty($launch['phaseName'])) {
                    $writer->writeAttribute('name', $launch['phaseName']);
                }
                $writer->text($launch['phase']);
                $writer->endElement();
                $writer->writeElement('launch:applicationID', $launch['applicationID']);
                $writer->startElement('launch:status');
                $writer->writeAttribute('s', $launch['status']);
                $writer->endElement();
                $writer->endElement(); // launch:infData
                $writer->endElement(); // extension
            } elseif ($resp['poll_msg_type'] === 'contactTransfer') {
                $writer->startElement('resData');
                    $writer->startElement('contact:trnData');
                    $writer->writeAttribute('xmlns:contact', 'urn:ietf:params:xml:ns:contact-1.0');
                    $writer->writeElement('contact:id', $resp['identifier']);
                    $writer->writeElement('contact:trStatus', $resp['obj_trStatus']);
                    $writer->writeElement('contact:reID', $resp['obj_reID']);
                    $writer->writeElement('contact:reDate', $resp['obj_reDate']);
                    $writer->writeElement('contact:acID', $resp['obj_acID']);
                    $writer->writeElement('contact:acDate', $resp['obj_acDate']);
                    $writer->endElement();  // End of 'contact:trnData'
                $writer->endElement();  // End of 'resData'
            } elseif ($resp['poll_msg_type'] === 'maintenance' && empty($resp['unhandled_maintenance'])) {
                $writer->startElement('resData');
                $writer->startElement('maint:infData');
                $writer->writeAttribute('xmlns:maint', 'urn:ietf:params:xml:ns:epp:maintenance-1.0');
                $this->_maintenanceItem($writer, $resp['maintenance']);
                $writer->endElement(); // maint:infData
                $writer->endElement(); // resData
            }
        }
        
        $this->_postamble($writer, $resp);

    }

    private function _check_contact($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($this->epp_success($resp['resultCode'])) {

            $writer->startElement('resData');
                $writer->startElement('contact:chkData');
                $writer->writeAttribute('xmlns:contact', 'urn:ietf:params:xml:ns:contact-1.0');
                $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:contact-1.0 contact-1.0.xsd');
                
            foreach ($resp['ids'] as $ids) {
                $writer->startElement('contact:cd');
                    $writer->startElement('contact:id');
                        $writer->writeAttribute('avail', $ids[1]);
                        $writer->text($ids[0]);
                    $writer->endElement(); // End of 'contact:id'
                    
                    if (isset($ids[2])) {
                        $writer->writeElement('contact:reason', $ids[2]);
                    }
                $writer->endElement();  // End of 'contact:cd'
            }
                
                $writer->endElement();  // End of 'contact:chkData'
            $writer->endElement();  // End of 'resData'
        }

        $this->_postamble($writer, $resp);
    }
    
    private function _info_contact($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($this->epp_success($resp['resultCode'])) {

            $writer->startElement('resData');
                $writer->startElement('contact:infData');
                $writer->writeAttribute('xmlns:contact', 'urn:ietf:params:xml:ns:contact-1.0');
                $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:contact-1.0 contact-1.0.xsd');
                $writer->writeElement('contact:id', $resp['id']);
                $writer->writeElement('contact:roid', $resp['roid']);
                // Handle 'contact:status'
                if (isset($resp['status']) && is_array($resp['status'])) {
                    foreach ($resp['status'] as $s) {
                        if (isset($s[1]) && isset($s[2])) {
                            $writer->startElement('contact:status');
                            $writer->writeAttribute('s', $s[0]);
                            $writer->writeAttribute('lang', $s[1]);
                            $writer->text($s[2]);
                            $writer->endElement();
                        } else {
                            $writer->startElement('contact:status');
                            $writer->writeAttribute('s', $s[0]);
                            $writer->endElement();
                        }
                    }
                }

                // Handle 'contact:postalInfo'
                foreach ($resp['postal'] as $t => $postalData) {
                    $writer->startElement('contact:postalInfo');
                    $writer->writeAttribute('type', $t);
                    $writer->writeElement('contact:name', $postalData['name']);
                    $writer->writeElement('contact:org', $postalData['org']);
                    $writer->startElement('contact:addr');
                        foreach ($postalData['street'] as $s) {
                            if ($s) {
                                $writer->writeElement('contact:street', $s);
                            }
                        }
                        $writer->writeElement('contact:city', $postalData['city']);
                        if (isset($postalData['sp'])) {
                            $writer->writeElement('contact:sp', $postalData['sp']);
                        }
                        if (isset($postalData['pc'])) {
                            $writer->writeElement('contact:pc', $postalData['pc']);
                        }
                        $writer->writeElement('contact:cc', $postalData['cc']);
                    $writer->endElement();  // End of 'contact:addr'
                    $writer->endElement();  // End of 'contact:postalInfo'
                }

                // contact:voice
                if (isset($resp['voice_x']) && $resp['voice'] !== null) {
                    $writer->startElement('contact:voice');
                    $writer->writeAttribute('x', $resp['voice_x']);
                    $writer->text($resp['voice']);
                    $writer->endElement();
                } else {
                    $writer->writeElement('contact:voice', $resp['voice']);
                }

                // contact:fax
                if (isset($resp['fax_x']) && $resp['fax'] !== null) {
                    $writer->startElement('contact:fax');
                    $writer->writeAttribute('x', $resp['fax_x']);
                    $writer->text($resp['fax']);
                    $writer->endElement();
                } else {
                    $writer->writeElement('contact:fax', $resp['fax']);
                }

                $writer->writeElement('contact:email', $resp['email']);
                $writer->writeElement('contact:clID', $resp['clID']);
                $writer->writeElement('contact:crID', $resp['crID']);
                $crDate = new \DateTime($resp['crDate']);
                $crDateFormatted = $crDate->format('Y-m-d\TH:i:s.v\Z');
                $writer->writeElement('contact:crDate', $crDateFormatted);
                if (isset($resp['upID'])) {
                    $writer->writeElement('contact:upID', $resp['upID']);
                }
                if (isset($resp['upDate'])) {
                    $upDate = new \DateTime($resp['upDate']);
                    $upDateFormatted = $upDate->format('Y-m-d\TH:i:s.v\Z');
                    $writer->writeElement('contact:upDate', $upDateFormatted);
                }
                if (isset($resp['trDate'])) {
                    $trDate = new \DateTime($resp['trDate']);
                    $trDateFormatted = $trDate->format('Y-m-d\TH:i:s.v\Z');
                    $writer->writeElement('contact:trDate', $trDateFormatted);
                }

                // Handling 'contact:authInfo'
                if ($resp['authInfo'] === 'valid') {
                    $writer->startElement('contact:authInfo');
                    if ($resp['authInfo_type'] === 'pw') {
                        $writer->writeElement('contact:pw', $resp['authInfo_val']);
                    } elseif ($resp['authInfo_type'] === 'ext') {
                        $writer->writeElement('contact:ext', $resp['authInfo_val']);
                    }
                    $writer->endElement();  // End of 'contact:authInfo'
                }

                if (isset($resp['disclose'])) {
                    $writer->startElement('contact:disclose');
                    $writer->writeAttribute('flag', $resp['disclose']['flag']); // 1 = disclose, 0 = restrict

                    foreach ($resp['disclose']['fields'] as $field) {
                        $writer->startElement('contact:' . $field['name']);
                        if (isset($field['type'])) {
                            $writer->writeAttribute('type', $field['type']);
                        }
                        $writer->endElement();
                    }

                    $writer->endElement(); // End of contact:disclose
                }

                $writer->endElement();  // End of 'contact:infData'
            $writer->endElement();  // End of 'resData'

            // Handling the extension part
            if (isset($resp['nin']) && isset($resp['nin_type'])) {
                $writer->startElement('extension');
                    $writer->startElement('identica:infData');
                        $writer->writeAttribute('xmlns:identica', 'https://namingo.org/epp/identica-1.0');
                        $writer->writeAttribute('xsi:schemaLocation', 'https://namingo.org/epp/identica-1.0 identica-1.0.xsd');
            
                        $writer->startElement('identica:nin');
                            $writer->writeAttribute('type', $resp['nin_type']);
                            $writer->text($resp['nin']);
                        $writer->endElement();  // End of 'identica:nin'
                        
                        // Validation status
                        if (isset($resp['validation'])) {
                            $writer->writeElement('identica:status', $resp['validation']);
                        }

                        // Validation timestamp
                        if (!empty($resp['validation_stamp'])) {
                            $stamp = new \DateTime($resp['validation_stamp']);
                            $writer->writeElement('identica:date', $stamp->format('Y-m-d H:i:s.v'));
                        }

                        // Validation log
                        if (!empty($resp['validation_log'])) {
                            $writer->writeElement('identica:details', $resp['validation_log']);
                        }
                    
                    $writer->endElement();  // End of 'identica:infData'
                $writer->endElement();  // End of 'extension'
            }
        }

        $this->_postamble($writer, $resp);
    }

    private function _transfer_contact($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($this->epp_success($resp['resultCode'])) {
            $writer->startElement('resData');
                $writer->startElement('contact:trnData');
                $writer->writeAttribute('xmlns:contact', 'urn:ietf:params:xml:ns:contact-1.0');
                $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:contact-1.0 contact-1.0.xsd');
                $writer->writeElement('contact:id', $resp['id']);
                $writer->writeElement('contact:trStatus', $resp['trStatus']);
                $writer->writeElement('contact:reID', $resp['reID']);
                $reDate = new \DateTime($resp['reDate']);
                $reDateFormatted = $reDate->format('Y-m-d\TH:i:s.v\Z');
                $writer->writeElement('contact:reDate', $reDateFormatted);    
                $writer->writeElement('contact:acID', $resp['acID']);
                $acDate = new \DateTime($resp['acDate']);
                $acDateFormatted = $acDate->format('Y-m-d\TH:i:s.v\Z');
                $writer->writeElement('contact:acDate', $acDateFormatted);    
                $writer->endElement();  // End of 'contact:trnData'
            $writer->endElement();  // End of 'resData'
        }

        $this->_postamble($writer, $resp);
    }

    private function _create_contact($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($this->epp_success($resp['resultCode'])) {
            $writer->startElement('resData');
                $writer->startElement('contact:creData');
                $writer->writeAttribute('xmlns:contact', 'urn:ietf:params:xml:ns:contact-1.0');
                $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:contact-1.0 contact-1.0.xsd');
                $writer->writeElement('contact:id', $resp['id']);
                $crDate = new \DateTime($resp['crDate']);
                $crDateFormatted = $crDate->format('Y-m-d\TH:i:s.v\Z');
                $writer->writeElement('contact:crDate', $crDateFormatted);
                $writer->endElement();  // End of 'contact:creData'
            $writer->endElement();  // End of 'resData'
        }

        $this->_postamble($writer, $resp);
    }

    private function _check_domain($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($this->epp_success($resp['resultCode'])) {
            // Begin the extension part if any of the extensions are present
            if (isset($resp['launchCheck'])) {
                $writer->startElement('extension');

                // Handle claims
                if ($resp['launchCheckType'] === 'claims') {
                    $writer->startElement('launch:chkData');
                    $writer->writeAttribute('xmlns:launch', 'urn:ietf:params:xml:ns:launch-1.0');

                    // launch:phase
                    $writer->startElement('launch:phase');
                    if (!empty($resp['launchPhaseName'])) {
                        $writer->writeAttribute('name', $resp['launchPhaseName']);
                    }
                    $writer->text($resp['launchPhase']);
                    $writer->endElement();
                    
                    foreach ($resp['names'] as $names) {
                        $writer->startElement('launch:cd');
                            $writer->startElement('launch:name');
                                $writer->writeAttribute('exists', $names[1]);
                                $writer->text($names[0]);
                            $writer->endElement();  // End of 'launch:name'
                            if (isset($names[2])) {
                                $writer->startElement('launch:claimKey');
                                    $writer->text($names[2]);
                                $writer->endElement();  // End of 'launch:claimKey'
                            }
                        $writer->endElement();  // End of 'launch:cd'
                    }

                    $writer->endElement();  // End of 'launch:chkData'
                } else if ($resp['launchCheckType'] === 'trademark') {
                    $writer->startElement('launch:chkData');
                    $writer->writeAttribute('xmlns:launch', 'urn:ietf:params:xml:ns:launch-1.0');
                
                    foreach ($resp['names'] as $names) {
                        $writer->startElement('launch:cd');
                            $writer->startElement('launch:name');
                                $writer->writeAttribute('exists', $names[1]);
                                $writer->text($names[0]);
                            $writer->endElement();  // End of 'launch:name'
                            if (isset($names[2])) {
                                $writer->startElement('launch:claimKey');
                                    $writer->text($names[2]);
                                $writer->endElement();  // End of 'launch:claimKey'
                            }
                        $writer->endElement();  // End of 'launch:cd'
                    }

                    $writer->endElement();  // End of 'launch:chkData'
                }

                $writer->endElement();  // End of 'extension'
            } else {
                $writer->startElement('resData');
                    $writer->startElement('domain:chkData');
                    $writer->writeAttribute('xmlns:domain', 'urn:ietf:params:xml:ns:domain-1.0');
                    $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd');
                    foreach ($resp['names'] as $names) {
                        $writer->startElement('domain:cd');
                            $writer->startElement('domain:name');
                                $writer->writeAttribute('avail', $names[1]);
                                $writer->text($names[0]);
                            $writer->endElement();  // End of 'domain:name'
                            if (isset($names[2])) {
                                $writer->writeElement('domain:reason', $names[2]);
                            }
                        $writer->endElement();  // End of 'domain:cd'
                    }
                    $writer->endElement();  // End of 'domain:chkData'
                $writer->endElement();  // End of 'resData'
                
                if (isset($resp['fees'])) {
                    $writer->startElement('extension');
                    
                    $writer->startElement('fee:chkData');
                    $writer->writeAttribute('xmlns:fee', 'urn:ietf:params:xml:ns:epp:fee-1.0');

                    $writer->writeElement('fee:currency', $resp['fee_currency']);
                    foreach ($resp['fees'] as ['class' => $class, 'commands' => $fees]) {
                        $available = !in_array(0, array_column($fees, 'avail'), true);
                        $writer->startElement('fee:cd');
                        $writer->writeAttribute('avail', $available ? 1 : 0);
                        $writer->writeElement('fee:objID', $fees[0]['name']);
                        if ($available) {
                            if ($class !== null) {
                                $writer->writeElement('fee:class', $class);
                            }
                            foreach ($fees as $fee) {
                                $writer->startElement('fee:command');
                                $writer->writeAttribute('name', $fee['command']);
                                $writer->writeAttribute('standard', (int)$fee['standard']);
                                if ($fee['command'] !== 'restore') {
                                    $writer->startElement('fee:period');
                                    $writer->writeAttribute('unit', $fee['period_unit']);
                                    $writer->text($fee['period']);
                                    $writer->endElement();
                                }

                                $writer->startElement('fee:fee');
                                if (in_array($fee['command'], ['create', 'renew', 'transfer'], true)) {
                                    $writer->writeAttribute('refundable', 1);
                                    $writer->writeAttribute('grace-period', 'P5D');
                                }
                                $writer->text($fee['fee']);
                                $writer->endElement();
                                $writer->endElement();
                            }
                        } else {
                            $writer->writeElement('fee:reason', current(array_filter(array_column($fees, 'reason'))) ?: 'Fee unavailable');
                        }
                        $writer->endElement();
                    }
                    
                    $writer->endElement();  // End of 'fee:chkData'
                    $writer->endElement();  // End of 'extension'
                }
            }
        }

        $this->_postamble($writer, $resp);
    }

    private function _create_domain($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($this->epp_success($resp['resultCode'])) {
            $writer->startElement('resData');
                $writer->startElement('domain:creData');
                $writer->writeAttribute('xmlns:domain', 'urn:ietf:params:xml:ns:domain-1.0');
                $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd');
                $writer->writeElement('domain:name', $resp['name']);
                $crDate = new \DateTime($resp['crDate']);
                $crDateFormatted = $crDate->format('Y-m-d\TH:i:s.v\Z');
                $writer->writeElement('domain:crDate', $crDateFormatted);
                if (!empty($resp['exDate'])) {
                    $exDate = new \DateTime($resp['exDate']);
                    $exDateFormatted = $exDate->format('Y-m-d\TH:i:s.v\Z');
                    $writer->writeElement('domain:exDate', $exDateFormatted);
                }
                $writer->endElement();  // End of 'domain:creData'
            $writer->endElement();  // End of 'resData'
            
            if (!empty($resp['fee_include']) || isset($resp['launch_application_id'])) {
                $writer->startElement('extension');
            }
            if (!empty($resp['fee_include'])) {
                $writer->startElement('fee:creData');
                $writer->writeAttribute('xmlns:fee', 'urn:ietf:params:xml:ns:epp:fee-1.0');
                    
                $writer->writeElement('fee:currency', $resp['fee_currency']);
                $writer->startElement('fee:fee');
                    $writer->writeAttribute('refundable', 1);
                    $writer->writeAttribute('grace-period', 'P5D');
                    $writer->text($resp['fee_price']);
                $writer->endElement();  // End of 'fee:fee'                    

                $writer->endElement();  // End of 'fee:creData'
            }
            if (isset($resp['launch_application_id'])) {
                $writer->startElement('launch:creData');
                $writer->writeAttribute('xmlns:launch', 'urn:ietf:params:xml:ns:launch-1.0');
                $writer->startElement('launch:phase');
                if (!empty($resp['launch_phase_name'])) {
                    $writer->writeAttribute('name', $resp['launch_phase_name']);
                }
                $writer->text($resp['launch_phase']);
                $writer->endElement();
                $writer->writeElement('launch:applicationID', $resp['launch_application_id']);
                $writer->endElement(); // launch:creData
            }
            if (!empty($resp['fee_include']) || isset($resp['launch_application_id'])) {
                $writer->endElement();  // End of 'extension'
            }
        }

        $this->_postamble($writer, $resp);
    }

    private function _info_domain($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($this->epp_success($resp['resultCode'])) {
            $writer->startElement('resData');
                $writer->startElement('domain:infData');
                $writer->writeAttribute('xmlns:domain', 'urn:ietf:params:xml:ns:domain-1.0');
                $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd');
                $writer->writeElement('domain:name', $resp['name']);
                $writer->writeElement('domain:roid', $resp['roid']);
                if (is_array($resp['status'])) {
                    foreach ($resp['status'] as $s) {
                        if (isset($s[1]) && isset($s[2])) {
                            $writer->startElement('domain:status');
                            $writer->writeAttribute('s', $s[0]);
                            $writer->writeAttribute('lang', $s[1]);
                            $writer->text($s[2]);
                            $writer->endElement();
                        } else {
                            $writer->startElement('domain:status');
                            $writer->writeAttribute('s', $s[0]);
                            $writer->endElement();
                        }
                    }
                } else {
                    $writer->startElement('domain:status');
                    $writer->writeAttribute('s', $resp['status']);
                    $writer->endElement();
                }

                if (isset($resp['registrant'])) {
                    $writer->writeElement('domain:registrant', $resp['registrant']);
                }
                foreach ($resp['contact'] as $t) {
                    $writer->startElement('domain:contact');
                    $writer->writeAttribute('type', $t[0]);
                    $writer->text($t[1]);
                    $writer->endElement();
                }
                if (isset($resp['hostObj']) && is_array($resp['hostObj'])) {
                    $writer->startElement('domain:ns');
                    foreach ($resp['hostObj'] as $host) {
                        $writer->writeElement('domain:hostObj', (string)$host[0]);
                    }
                    $writer->endElement();  // End of 'domain:ns'
                }
                if (isset($resp['return_host'])) {
                    if ($resp['return_host']) {
                        foreach ($resp['host'] as $h) {
                            $writer->writeElement('domain:host', $h);
                        }
                    }
                }
                $writer->writeElement('domain:clID', $resp['clID']);
                if (isset($resp['crID'])) {
                    $writer->writeElement('domain:crID', $resp['crID']);
                }
                if (isset($resp['crDate'])) {
                    $crDate = new \DateTime($resp['crDate']);
                    $crDateFormatted = $crDate->format('Y-m-d\TH:i:s.v\Z');
                    $writer->writeElement('domain:crDate', $crDateFormatted);
                }
                if (isset($resp['upID'])) {
                    $writer->writeElement('domain:upID', $resp['upID']);
                }
                if (isset($resp['upDate'])) {
                    $upDate = new \DateTime($resp['upDate']);
                    $upDateFormatted = $upDate->format('Y-m-d\TH:i:s.v\Z');
                    $writer->writeElement('domain:upDate', $upDateFormatted);
                }
                if (isset($resp['exDate'])) {
                    $exDate = new \DateTime($resp['exDate']);
                    $exDateFormatted = $exDate->format('Y-m-d\TH:i:s.v\Z');
                    $writer->writeElement('domain:exDate', $exDateFormatted);
                }
                if (isset($resp['trDate'])) {
                    $trDate = new \DateTime($resp['trDate']);
                    $trDateFormatted = $trDate->format('Y-m-d\TH:i:s.v\Z');
                    $writer->writeElement('domain:trDate', $trDateFormatted);
                }
                if ($resp['authInfo'] == 'valid') {
                    $writer->startElement('domain:authInfo');
                    if ($resp['authInfo_type'] == 'pw') {
                        $writer->writeElement('domain:pw', $resp['authInfo_val']);
                    } elseif ($resp['authInfo_type'] == 'ext') {
                        $writer->writeElement('domain:ext', $resp['authInfo_val']);
                    }
                    $writer->endElement();  // End of 'domain:authInfo'
                }

                $writer->endElement();  // End of 'domain:infData'
            $writer->endElement();  // End of 'resData'

            // Begin the extension part if any of the extensions are present
            if (isset($resp['rgpstatus']) || isset($resp['secDNS']) || isset($resp['launch_phase']) || isset($resp['allocation'])) {
                $writer->startElement('extension');

                // Handle RGP status
                if (isset($resp['rgpstatus'])) {
                    $writer->startElement('rgp:infData');
                    $writer->writeAttribute('xmlns:rgp', 'urn:ietf:params:xml:ns:rgp-1.0');
                    $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:rgp-1.0 rgp-1.0.xsd');
                    $writer->startElement('rgp:rgpStatus');
                    $writer->writeAttribute('s', $resp['rgpstatus']);
                    $writer->endElement();  // End of 'rgp:rgpStatus'
                    $writer->endElement();  // End of 'rgp:infData'
                }

                // Handle secDNS
                if (isset($resp['secDNS'])) {
                    $writer->startElement('secDNS:infData');
                    $writer->writeAttribute('xmlns:secDNS', 'urn:ietf:params:xml:ns:secDNS-1.1');
                    $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:secDNS-1.1 secDNS-1.1.xsd');

                    // maxsiglife
                    if (isset($resp['secDNS'][0]['maxSigLife'])) {
                        $writer->writeElement('secDNS:maxSigLife', $resp['secDNS'][0]['maxSigLife']);
                    }

                    // Handle secdns records
                    foreach ($resp['secDNS'] as $secData) {
                        // Start the DS data section
                        if (isset($secData['keyTag'])) {
                            $writer->startElement('secDNS:dsData');
                            
                            $writer->writeElement('secDNS:keyTag', $secData['keyTag']);
                            $writer->writeElement('secDNS:alg', $secData['alg']);
                            $writer->writeElement('secDNS:digestType', $secData['digestType']);
                            $writer->writeElement('secDNS:digest', $secData['digest']);
                            
                            // If keyData is present, nest it inside the current dsData section
                            if (isset($secData['keyData']) && is_array($secData['keyData'])) {
                                $writer->startElement('secDNS:keyData');
                                
                                $writer->writeElement('secDNS:flags', $secData['keyData']['flags']);
                                $writer->writeElement('secDNS:protocol', $secData['keyData']['protocol']);
                                $writer->writeElement('secDNS:alg', $secData['keyData']['alg']);
                                $writer->writeElement('secDNS:pubKey', $secData['keyData']['pubKey']);
                                
                                $writer->endElement();  // End of 'secDNS:keyData'
                            }

                            $writer->endElement();  // End of 'secDNS:dsData'
                        } elseif (isset($secData['keyData']) && is_array($secData['keyData'])) {
                            $writer->startElement('secDNS:keyData');
                            $writer->writeElement('secDNS:flags', $secData['keyData']['flags']);
                            $writer->writeElement('secDNS:protocol', $secData['keyData']['protocol']);
                            $writer->writeElement('secDNS:alg', $secData['keyData']['alg']);
                            $writer->writeElement('secDNS:pubKey', $secData['keyData']['pubKey']);
                            $writer->endElement();
                        }
                    }

                    $writer->endElement();  // End of 'secDNS:infData'
                }
                
                // Handle Launch Phase
                if (isset($resp['launch_phase'])) {
                    $writer->startElement('launch:infData');
                    $writer->writeAttribute('xmlns:launch', 'urn:ietf:params:xml:ns:launch-1.0');
                    $writer->startElement('launch:phase');
                    if (!empty($resp['launch_phase_name'])) {
                        $writer->writeAttribute('name', $resp['launch_phase_name']);
                    }
                    $writer->text($resp['launch_phase']);
                    $writer->endElement();
                    if (!empty($resp['launch_application_id'])) {
                        $writer->writeElement('launch:applicationID', $resp['launch_application_id']);
                    }
                    $writer->startElement('launch:status');
                    $writer->writeAttribute('s', $resp['launch_status']);
                    $writer->endElement();  // End of 'launch:status'
                    if (!empty($resp['launch_mark_xml'])) {
                        $writer->writeRaw($resp['launch_mark_xml']);
                    }
                    
                    $writer->endElement();  // End of 'launch:infData'
                }
                
                // Handle Allocation Token
                if (isset($resp['allocation'])) {
                    $writer->startElement('allocationToken:allocationToken');
                    $writer->writeAttribute('xmlns:allocationToken', 'urn:ietf:params:xml:ns:allocationToken-1.0');
                    $writer->text($resp['allocation']);
                    $writer->endElement();  // End of 'allocationToken:allocationToken'
                }

                $writer->endElement();  // End of 'extension'
            }
        }

        $this->_postamble($writer, $resp);
    }

    private function _feeTransformData($writer, $resp, string $element): void {
        if (!isset($resp['fee_price'])) {
            return;
        }
        $writer->startElement('extension');
        $writer->startElement('fee:' . $element);
        $writer->writeAttribute('xmlns:fee', 'urn:ietf:params:xml:ns:epp:fee-1.0');
        $writer->writeElement('fee:currency', $resp['fee_currency']);
        $writer->writeElement('fee:fee', $resp['fee_price']);
        $writer->endElement();
        $writer->endElement();
    }

    private function _renew_domain($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($this->epp_success($resp['resultCode'])) {
            $writer->startElement('resData');
                $writer->startElement('domain:renData');
                $writer->writeAttribute('xmlns:domain', 'urn:ietf:params:xml:ns:domain-1.0');
                $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd');
                $writer->writeElement('domain:name', $resp['name']);
                $exDate = new \DateTime($resp['exDate']);
                $exDateFormatted = $exDate->format('Y-m-d\TH:i:s.v\Z');
                $writer->writeElement('domain:exDate', $exDateFormatted);
                $writer->endElement();  // End of 'domain:renData'
            $writer->endElement();  // End of 'resData'
            $this->_feeTransformData($writer, $resp, 'renData');
        }

        $this->_postamble($writer, $resp);
    }

    private function _transfer_domain($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($this->epp_success($resp['resultCode'])) {
            $writer->startElement('resData');
                $writer->startElement('domain:trnData');
                $writer->writeAttribute('xmlns:domain', 'urn:ietf:params:xml:ns:domain-1.0');
                $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:domain-1.0 domain-1.0.xsd');
                $writer->writeElement('domain:name', $resp['name']);
                $writer->writeElement('domain:trStatus', $resp['trStatus']);
                $writer->writeElement('domain:reID', $resp['reID']);
                $reDate = new \DateTime($resp['reDate']);
                $reDateFormatted = $reDate->format('Y-m-d\TH:i:s.v\Z');
                $writer->writeElement('domain:reDate', $reDateFormatted);
                $writer->writeElement('domain:acID', $resp['acID']);
                $acDate = new \DateTime($resp['acDate']);
                $acDateFormatted = $acDate->format('Y-m-d\TH:i:s.v\Z');
                $writer->writeElement('domain:acDate', $acDateFormatted);
                if (isset($resp['exDate'])) {
                    $exDate = new \DateTime($resp['exDate']);
                    $exDateFormatted = $exDate->format('Y-m-d\TH:i:s.v\Z');
                    $writer->writeElement('domain:exDate', $exDateFormatted);
                }
                $writer->endElement();  // End of 'domain:trnData'
            $writer->endElement();  // End of 'resData'
            $this->_feeTransformData($writer, $resp, 'trnData');
        }

        $this->_postamble($writer, $resp);
    }

    private function _check_host($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($this->epp_success($resp['resultCode'])) {
            $writer->startElement('resData');
                $writer->startElement('host:chkData');
                $writer->writeAttribute('xmlns:host', 'urn:ietf:params:xml:ns:host-1.0');
                $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:host-1.0 host-1.0.xsd');
                foreach ($resp['names'] as $n) {
                    $writer->startElement('host:cd');
                    $writer->startElement('host:name');
                    $writer->writeAttribute('avail', $n[1]);
                    $writer->text($n[0]);
                    $writer->endElement();
                    if (isset($n[2])) {
                        $writer->writeElement('host:reason', $n[2]);
                    }
                    $writer->endElement();  // End of 'host:cd'
                }
                $writer->endElement();  // End of 'host:chkData'
            $writer->endElement();  // End of 'resData'
        }

        $this->_postamble($writer, $resp);
    }

    private function _create_host($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($this->epp_success($resp['resultCode'])) {
            $writer->startElement('resData');
                $writer->startElement('host:creData');
                $writer->writeAttribute('xmlns:host', 'urn:ietf:params:xml:ns:host-1.0');
                $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:host-1.0 host-1.0.xsd');
                $writer->writeElement('host:name', $resp['name']);
                $crDate = new \DateTime($resp['crDate']);
                $crDateFormatted = $crDate->format('Y-m-d\TH:i:s.v\Z');
                $writer->writeElement('host:crDate', $crDateFormatted);
                $writer->endElement();  // End of 'host:creData'
            $writer->endElement();  // End of 'resData'
        }

        $this->_postamble($writer, $resp);
    }

    private function _info_host($writer, $resp) {
        $this->_preamble($writer, $resp);
        
        if ($this->epp_success($resp['resultCode'])) {
            $writer->startElement('resData');
                $writer->startElement('host:infData');
                $writer->writeAttribute('xmlns:host', 'urn:ietf:params:xml:ns:host-1.0');
                $writer->writeAttribute('xsi:schemaLocation', 'urn:ietf:params:xml:ns:host-1.0 host-1.0.xsd');
                $writer->writeElement('host:name', $resp['name']);
                $writer->writeElement('host:roid', $resp['roid']);
                if (isset($resp['status']) && count($resp['status'])) {
                    foreach ($resp['status'] as $s) {
                        if (isset($s[1]) && isset($s[2])) {
                            $writer->startElement('host:status');
                            $writer->writeAttribute('s', $s[0]);
                            $writer->writeAttribute('lang', $s[1]);
                            $writer->text($s[2]);
                            $writer->endElement();
                        } else {
                            $writer->startElement('host:status');
                            $writer->writeAttribute('s', $s[0]);
                            $writer->endElement();
                        }
                    }
                }
                if (isset($resp['addr']) && !empty($resp['addr'])) {
                    foreach ($resp['addr'] as $a) {
                        $writer->startElement('host:addr');
                        $writer->writeAttribute('ip', 'v' . $a[0]);
                        $writer->text($a[1]);
                        $writer->endElement();
                    }
                }
                $writer->writeElement('host:clID', $resp['clID']);
                $writer->writeElement('host:crID', $resp['crID']);
                $crDate = new \DateTime($resp['crDate']);
                $crDateFormatted = $crDate->format('Y-m-d\TH:i:s.v\Z');
                $writer->writeElement('host:crDate', $crDateFormatted);
                if (isset($resp['upID'])) {
                    $writer->writeElement('host:upID', $resp['upID']);
                }
                if (isset($resp['upDate'])) {
                    $upDate = new \DateTime($resp['upDate']);
                    $upDateFormatted = $upDate->format('Y-m-d\TH:i:s.v\Z');
                    $writer->writeElement('host:upDate', $upDateFormatted);
                }
                if (isset($resp['trDate'])) {
                    $trDate = new \DateTime($resp['trDate']);
                    $trDateFormatted = $trDate->format('Y-m-d\TH:i:s.v\Z');
                    $writer->writeElement('host:trDate', $trDateFormatted);
                }
                $writer->endElement();  // End of 'host:infData'
            $writer->endElement();  // End of 'resData'
        }

        $this->_postamble($writer, $resp);
    }

    private function _maintenanceId($writer, array $item): void {
        $writer->startElement('maint:id');
        if (!empty($item['name'])) {
            $writer->writeAttribute('name', $item['name']);
        }
        if (!empty($item['nameLang'])) {
            $writer->writeAttribute('lang', $item['nameLang']);
        }
        $writer->text($item['id']);
        $writer->endElement();
    }

    private function _maintenanceItem($writer, array $item): void {
        $writer->startElement('maint:item');
        $this->_maintenanceId($writer, $item);
        foreach (($item['types'] ?? []) as $type) {
            $writer->startElement('maint:type');
            if (isset($type['lang'])) {
                $writer->writeAttribute('lang', $type['lang']);
            }
            $writer->text($type['text']);
            $writer->endElement();
        }
        if (isset($item['pollType'])) {
            $writer->writeElement('maint:pollType', $item['pollType']);
        }
        $writer->startElement('maint:systems');
        foreach ($item['systems'] as $system) {
            $writer->startElement('maint:system');
            $writer->writeElement('maint:name', $system['name']);
            if (!empty($system['host'])) {
                $writer->writeElement('maint:host', $system['host']);
            }
            $writer->writeElement('maint:impact', $system['impact']);
            $writer->endElement();
        }
        $writer->endElement(); // systems
        $writer->startElement('maint:environment');
        $writer->writeAttribute('type', $item['environment']['type']);
        if (!empty($item['environment']['name'])) {
            $writer->writeAttribute('name', $item['environment']['name']);
        }
        $writer->endElement();
        $writer->writeElement('maint:start', $item['start']);
        $writer->writeElement('maint:end', $item['end']);
        $writer->writeElement('maint:reason', $item['reason']);
        if (!empty($item['detail'])) {
            $writer->writeElement('maint:detail', $item['detail']);
        }
        foreach (($item['descriptions'] ?? []) as $description) {
            $writer->startElement('maint:description');
            if (isset($description['lang'])) {
                $writer->writeAttribute('lang', $description['lang']);
            }
            if (isset($description['type'])) {
                $writer->writeAttribute('type', $description['type']);
            }
            $writer->text($description['text']);
            $writer->endElement();
        }
        if (!empty($item['tlds'])) {
            $writer->startElement('maint:tlds');
            foreach ($item['tlds'] as $tld) {
                $writer->writeElement('maint:tld', $tld);
            }
            $writer->endElement();
        }
        if (isset($item['intervention'])) {
            $writer->startElement('maint:intervention');
            $writer->writeElement('maint:connection', !empty($item['intervention']['connection']) ? 'true' : 'false');
            $writer->writeElement('maint:implementation', !empty($item['intervention']['implementation']) ? 'true' : 'false');
            $writer->endElement();
        }
        $writer->writeElement('maint:crDate', $item['crDate']);
        if (!empty($item['upDate'])) {
            $writer->writeElement('maint:upDate', $item['upDate']);
        }
        $writer->endElement(); // item
    }

    private function _info_maintenance($writer, $resp): void {
        $this->_preamble($writer, $resp);
        if ($this->epp_success($resp['resultCode'])) {
            $writer->startElement('resData');
            $writer->startElement('maint:infData');
            $writer->writeAttribute('xmlns:maint', 'urn:ietf:params:xml:ns:epp:maintenance-1.0');
            if (isset($resp['maintenance_list'])) {
                $writer->startElement('maint:list');
                foreach ($resp['maintenance_list'] as $item) {
                    $writer->startElement('maint:listItem');
                    $this->_maintenanceId($writer, $item);
                    foreach (['start', 'end', 'crDate', 'upDate'] as $key) {
                        if (!empty($item[$key])) {
                            $writer->writeElement('maint:' . $key, $item[$key]);
                        }
                    }
                    $writer->endElement();
                }
                $writer->endElement();
            } else {
                $this->_maintenanceItem($writer, $resp['maintenance']);
            }
            $writer->endElement(); // maint:infData
            $writer->endElement(); // resData
        }
        $this->_postamble($writer, $resp);
    }

    private function _info_balance($writer, $resp) {
        $this->_preamble($writer, $resp);
        if ($this->epp_success($resp['resultCode'])) {
            $this->_balanceInfData($writer, $resp['balance']);
        }
        $this->_postamble($writer, $resp);
    }

    private function _balanceInfData($writer, array $balance, bool $wrapResData = true): void {
        if ($wrapResData) {
            $writer->startElement('resData');
        }
        $writer->startElement('balance:infData');
        $writer->writeAttribute('xmlns:balance', 'urn:ietf:params:xml:ns:epp:balance-0.4');
        $writer->startElement('balance:balance');
        $writer->writeElement('balance:currency', $balance['currency']);
        $writer->writeElement('balance:balanceAvailable', $balance['balanceAvailable']);
        $writer->writeElement('balance:creditLine', $balance['creditLine']);
        $writer->writeElement('balance:cashBalance', $balance['cashBalance']);
        $writer->startElement('balance:executionLimit');
        $writer->writeAttribute('basedOn', 'cashBalance');
        $writer->text($balance['executionLimit']);
        $writer->endElement();
        $writer->startElement('balance:notificationThreshold');
        $writer->writeAttribute('basedOn', 'cashBalance');
        $writer->text($balance['notificationThreshold']);
        $writer->endElement();
        $writer->endElement(); // balance:balance
        $writer->endElement(); // balance:infData
        if ($wrapResData) {
            $writer->endElement(); // resData
        }
    }

}
