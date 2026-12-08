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

use App\Models\Tickets;
use App\Lib\Mail;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Container\ContainerInterface;

class SupportController extends Controller
{
    public function view(Request $request, Response $response)
    {
        return view($response,'admin/support/view.twig');
    }

    public function newticket(Request $request, Response $response)
    {
        if ($request->getMethod() === 'POST') {
            // Retrieve POST data
            $data = $request->getParsedBody();
            $db = $this->container->get('db');
            $categories = $db->select("SELECT * FROM ticket_categories");
            
            $category = $data['category'] ?? null;
            $subject = htmlspecialchars($data['subject'], ENT_QUOTES, 'UTF-8') ?? null;
            $message = $data['message'] ?? null;

            $reportedDomain   = $data['reported_domain'] ?? null;
            $natureOfAbuse    = $data['nature_of_abuse'] ?? null;
            $evidence         = $data['evidence'] ?? null;
            $relevantUrls     = $data['relevant_urls'] ?? null;
            $dateOfIncident   = $data['date_of_incident'] ?? null;

            if (!$subject) {
                $this->container->get('flash')->addMessage('error', 'Please enter a subject');
                return $response->withHeader('Location', '/support/new')->withStatus(302);
            }
            
            if (!$message) {
                $this->container->get('flash')->addMessage('error', 'Please enter a message');
                return $response->withHeader('Location', '/support/new')->withStatus(302);
            }
            
            if (mb_strlen($message, 'UTF-8') > 5000) {
                $this->container->get('flash')->addMessage('error', 'The provided message exceeds the 5,000 character limit');
                return $response->withHeader('Location', '/support/new')->withStatus(302);
            }

            if ($category == 8) {
                if (
                    empty($reportedDomain) ||
                    empty($natureOfAbuse) ||
                    empty($evidence) ||
                    empty($relevantUrls) ||
                    empty($dateOfIncident)
                ) {
                    $this->container->get('flash')->addMessage('error', 'All abuse-related fields are required for Abuse Notifications.');
                    return $response->withHeader('Location', '/support/new')->withStatus(302);
                }
            }

            try {    
                $db->beginTransaction();
                $currentDateTime = new \DateTime();
                $crdate = $currentDateTime->format('Y-m-d H:i:s.v');
                $db->insert(
                    'support_tickets',
                    [
                        'user_id' => $_SESSION['auth_user_id'],
                        'category_id' => $category,
                        'subject' => $subject,
                        'message' => $message,
                        'status' => 'Open',
                        'priority' => 'Medium',
                        'reported_domain' => $reportedDomain,
                        'nature_of_abuse' => $natureOfAbuse,
                        'evidence' => $evidence,
                        'relevant_urls' => $relevantUrls,
                        'date_of_incident' => $dateOfIncident ?: null,
                        'date_created' => $crdate,
                        'last_updated' => null,
                    ]
                );
                $ticket_id = $db->getLastInsertId(envi('DB_DRIVER') === 'pgsql' ? 'support_tickets_id_seq' : null);

                $db->commit();
                
                $link = envi('APP_URL').'/ticket/'.$ticket_id;
                $email = $db->selectValue('SELECT email FROM users WHERE id = ?', [$_SESSION['auth_user_id']]);
                $registry = $db->selectValue('SELECT value FROM settings WHERE name = ?', ['company_name']);
                $crdate = $currentDateTime->format('Y-m-d H:i:s.v');
                $message = file_get_contents(__DIR__.'/../../resources/views/mail/ticket.html');
                $placeholders = ['{registry}', '{link}', '{app_name}', '{app_url}', '{crdate}', '{ticket_id}', '{subject}'];
                $replacements = [$registry, $link, envi('APP_NAME'), envi('APP_URL'), $crdate, $ticket_id, $subject];
                $message = str_replace($placeholders, $replacements, $message);            
                $mailsubject = '[' . envi('APP_NAME') . '] New Support Ticket Created';
                $from = ['email'=>envi('MAIL_FROM_ADDRESS'), 'name'=>envi('MAIL_FROM_NAME')];
                $to = ['email'=>$email, 'name'=>''];
                // send message
                Mail::send($mailsubject, $message, $from, $to);
            } catch (Exception $e) {
                $db->rollBack();

                $this->container->get('flash')->addMessage('error', 'Database error: ' . $e->getMessage());
                return $response->withHeader('Location', '/support/new')->withStatus(302);
            }
            
            $this->container->get('flash')->addMessage('success', 'Support ticket ' . $subject . ' has been created successfully!');
            return $response->withHeader('Location', '/support')->withStatus(302);          
        }
        
        $db = $this->container->get('db');
        $categories = $db->select("SELECT * FROM ticket_categories");
        
        // Default view for GET requests or if POST data is not set
        return view($response,'admin/support/newticket.twig', [
            'categories' => $categories,
        ]);
    }
    
    public function viewTicket(Request $request, Response $response, $args)
    {
        $ticketNumber = filter_var($args, FILTER_VALIDATE_INT);
        $db = $this->container->get('db');

        if ($ticketNumber === false) {
            $this->container->get('flash')->addMessage('error', 'Invalid ticket number');
            return $response->withHeader('Location', '/support')->withStatus(302);
        }
        
        $ticket_owner = $db->selectValue('SELECT user_id FROM support_tickets WHERE id = ?', [$ticketNumber]);
            
        if ($ticket_owner != $_SESSION['auth_user_id'] && $_SESSION["auth_roles"] != 0) {
            return $response->withHeader('Location', '/support')->withStatus(302);
        }

        // Get the current URI
        $uri = $request->getUri()->getPath();
        
        $ticket = $db->selectRow('SELECT st.*, u.username AS ticket_creator, st.user_id, staff.username AS assignee_name
                FROM support_tickets AS st 
                JOIN users AS u ON st.user_id = u.id 
                LEFT JOIN users AS staff ON st.assigned_to = staff.id
                WHERE st.id = ?', [$ticketNumber]);

        if ($ticket) {
            $replies = $db->select('SELECT tr.*, u.username AS responder_name, tr.responder_id 
                FROM ticket_responses AS tr 
                JOIN users AS u ON tr.responder_id = u.id 
                WHERE tr.ticket_id = ?
                ORDER BY tr.date_created ASC', [$ticketNumber]);
            $category = $db->selectValue('SELECT name FROM ticket_categories WHERE id = ?', [$ticket['category_id']]);
            
            $subject = $ticket['subject'];

            // Extract the domain (last word that looks like a domain)
            if (preg_match('/\b([a-z0-9.-]+\.[a-z]{2,})\b/i', $subject, $matches)) {
                $domainName = $matches[1];
            } else {
                $domainName = null;
            }

            $transferUsers = (int) ($_SESSION['auth_roles'] ?? -1) === 0
                ? $db->select('SELECT id, username, email FROM users WHERE status = 0 AND id != ? ORDER BY username', [$ticket['user_id']])
                : [];

            $staffUsers = (int) ($_SESSION['auth_roles'] ?? -1) === 0
                ? $db->select('SELECT id, username FROM users WHERE status = 0 AND roles_mask = 0 ORDER BY username')
                : [];

            $_SESSION['current_ticket'] = [$ticket['id']];
            return view($response,'admin/support/viewTicket.twig', [
                'ticket' => $ticket,
                'replies' => $replies,
                'category' => $category,
                'currentUri' => $uri,
                'domain_name' => $domainName,
                'user_id' => $_SESSION['auth_user_id'],
                'staff_users' => $staffUsers,
                'transfer_users' => $transferUsers
            ]);
        } else {
            $this->container->get('flash')->addMessage('error', 'Invalid ticket number');
            return $response->withHeader('Location', '/support')->withStatus(302);
        }
    }
    
    public function replyTicket(Request $request, Response $response)
    {
        if ($request->getMethod() === 'POST') {
            // Retrieve POST data
            $data = $request->getParsedBody();
            $db = $this->container->get('db');
            // Get the current URI
            $uri = $request->getUri()->getPath();
            $categories = $db->select("SELECT * FROM ticket_categories");
            
            if (!empty($_SESSION['current_ticket'])) {
                $ticket_id = $_SESSION['current_ticket'][0];
            } else {
                $this->container->get('flash')->addMessage('error', 'No ticket selected');
                return $response->withHeader('Location', '/support')->withStatus(302);
            }
            $responseText = $data['responseText'] ?? null;

            if (mb_strlen($responseText, 'UTF-8') > 5000) {
                $this->container->get('flash')->addMessage('error', 'The provided message exceeds the 5,000 character limit');
                return $response->withHeader('Location', '/ticket/'.$ticket_id)->withStatus(302);
            }

            $ticket_owner = $db->selectValue('SELECT user_id FROM support_tickets WHERE id = ?', [$ticket_id]);
            
            if ($ticket_owner != $_SESSION['auth_user_id'] && $_SESSION["auth_roles"] != 0) {
                $this->container->get('flash')->addMessage('error', 'You do not have permission to perform this action');
                return $response->withHeader('Location', '/support')->withStatus(302);
            }

            if (!$responseText) {
                $this->container->get('flash')->addMessage('error', 'Please enter a reply');
                return $response->withHeader('Location', '/ticket/'.$ticket_id)->withStatus(302);
            }
 
            try {    
                $currentDateTime = new \DateTime();
                $crdate = $currentDateTime->format('Y-m-d H:i:s.v');
                
                $db->insert(
                    'ticket_responses',
                    [
                        'ticket_id' => $ticket_id,
                        'responder_id' => $_SESSION['auth_user_id'],
                        'response' => $responseText,
                        'date_created' => $crdate,
                    ]
                );
                
                $db->update(
                    'support_tickets',
                    [
                        'status' => 'In Progress',
                        'last_updated' => $crdate
                    ],
                    [
                        'id' => $ticket_id
                    ]
                );

                $link = envi('APP_URL').'/ticket/'.$ticket_id;
                $email = $db->selectValue('SELECT email FROM users WHERE id = ?', [$_SESSION['auth_user_id']]);
                $registry = $db->selectValue('SELECT value FROM settings WHERE name = ?', ['company_name']);
                $responseBrief = mb_substr($responseText, 0, 100);
                if (mb_strlen($responseText) > 100) {
                    $responseBrief .= "...";
                }
                $message = file_get_contents(__DIR__.'/../../resources/views/mail/ticket-reply.html');
                $placeholders = ['{registry}', '{link}', '{app_name}', '{app_url}', '{latest}', '{ticket_id}'];
                $replacements = [$registry, $link, envi('APP_NAME'), envi('APP_URL'), $responseBrief, $ticket_id];
                $message = str_replace($placeholders, $replacements, $message);            
                $mailsubject = '[' . envi('APP_NAME') . '] Update on Your Support Ticket';
                $from = ['email'=>envi('MAIL_FROM_ADDRESS'), 'name'=>envi('MAIL_FROM_NAME')];
                $to = ['email'=>$email, 'name'=>''];
                // send message
                Mail::send($mailsubject, $message, $from, $to);

                unset($_SESSION['current_ticket']);
                $this->container->get('flash')->addMessage('success', 'Reply has been posted successfully on ' . $crdate);
                return $response->withHeader('Location', '/ticket/'.$ticket_id)->withStatus(302);
            } catch (Exception $e) {
                $this->container->get('flash')->addMessage('error', 'Database error: '.$e->getMessage());
                return $response->withHeader('Location', '/ticket/'.$ticket_id)->withStatus(302);
            }
        }
    }
    
    public function statusTicket(Request $request, Response $response)
    {
        if ($request->getMethod() === 'POST') {
            // Retrieve POST data
            $data = $request->getParsedBody();
            $db = $this->container->get('db');
            // Get the current URI
            $uri = $request->getUri()->getPath();
            $categories = $db->select("SELECT * FROM ticket_categories");
            
            if (!empty($_SESSION['current_ticket'])) {
                $ticket_id = $_SESSION['current_ticket'][0];
            } else {
                $this->container->get('flash')->addMessage('error', 'No ticket selected');
                return $response->withHeader('Location', '/support')->withStatus(302);
            }
            $action = $data['action'] ?? null;
            
            $ticket_owner = $db->selectValue('SELECT user_id FROM support_tickets WHERE id = ?', [$ticket_id]);
            
            if ($ticket_owner != $_SESSION['auth_user_id'] && $_SESSION["auth_roles"] != 0) {
                $this->container->get('flash')->addMessage('error', 'You do not have permission to perform this action');
                return $response->withHeader('Location', '/support')->withStatus(302);
            }
            
            if (!$action) {
                $this->container->get('flash')->addMessage('error', 'Please select an action');
                return $response->withHeader('Location', '/ticket/'.$ticket_id)->withStatus(302);
            }

            try {    
                $currentDateTime = new \DateTime();
                $update = $currentDateTime->format('Y-m-d H:i:s.v');
                
                if ($action === 'close') {
                    $db->update(
                        'support_tickets',
                        [
                            'status' => 'Closed',
                            'last_updated' => $update
                        ],
                        [
                            'id' => $ticket_id
                        ]
                    );
                    $this->container->get('flash')->addMessage('success', 'Ticket has been closed successfully');
                    return $response->withHeader('Location', '/ticket/'.$ticket_id)->withStatus(302);
                } else if ($action === 'escalate') {            
                    $db->update(
                        'support_tickets',
                        [
                            'priority' => 'High',
                            'last_updated' => $update
                        ],
                        [
                            'id' => $ticket_id
                        ]
                    );
                    $this->container->get('flash')->addMessage('success', 'Ticket has been escalated successfully');
                    return $response->withHeader('Location', '/ticket/'.$ticket_id)->withStatus(302);
                } else if ($action === 'reopen') {
                    $db->update(
                        'support_tickets',
                        [
                            'status' => 'In Progress',
                            'last_updated' => $update
                        ],
                        [
                            'id' => $ticket_id
                        ]
                    );
                    unset($_SESSION['current_ticket']);
                    $this->container->get('flash')->addMessage('success', 'Ticket has been reopened successfully');
                    return $response->withHeader('Location', '/ticket/'.$ticket_id)->withStatus(302);
                } else {
                    $this->container->get('flash')->addMessage('error', 'Incorrect action specified');
                    return $response->withHeader('Location', '/ticket/'.$ticket_id)->withStatus(302);
                }

            } catch (Exception $e) {
                $this->container->get('flash')->addMessage('error', 'Database error: '.$e->getMessage());
                return $response->withHeader('Location', '/ticket/'.$ticket_id)->withStatus(302);
            }
        }
    }

    public function assignTicket(Request $request, Response $response)
    {
        if ((int) ($_SESSION['auth_roles'] ?? -1) !== 0) {
            $this->container->get('flash')->addMessage('error', 'You do not have permission to perform this action');
            return $response->withHeader('Location', '/support')->withStatus(302);
        }

        $data = $request->getParsedBody();
        $ticketId = filter_var($data['ticket_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $assignedTo = ($data['assigned_to'] ?? null) === '' ? null
            : filter_var($data['assigned_to'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (!$ticketId || $assignedTo === false) {
            $this->container->get('flash')->addMessage('error', 'Invalid ticket or administrator');
            return $response->withHeader('Location', '/support')->withStatus(302);
        }

        $db = $this->container->get('db');
        if (!$db->selectValue('SELECT id FROM support_tickets WHERE id = ?', [$ticketId])
            || ($assignedTo !== null && !$db->selectValue('SELECT id FROM users WHERE id = ? AND status = 0 AND roles_mask = 0', [$assignedTo]))) {
            $this->container->get('flash')->addMessage('error', 'Ticket or active administrator not found');
            return $response->withHeader('Location', '/support')->withStatus(302);
        }

        try {
            $db->update('support_tickets', [
                'assigned_to' => $assignedTo,
                'last_updated' => (new \DateTime())->format('Y-m-d H:i:s.v'),
            ], ['id' => $ticketId]);
        } catch (\Throwable $e) {
            $this->container->get('flash')->addMessage('error', 'Unable to assign ticket');
            return $response->withHeader('Location', '/ticket/'.$ticketId)->withStatus(302);
        }

        $this->container->get('flash')->addMessage('success', 'Ticket assignment has been updated successfully');
        return $response->withHeader('Location', '/ticket/'.$ticketId)->withStatus(302);
    }

    public function transferTicket(Request $request, Response $response)
    {
        if ((int) ($_SESSION['auth_roles'] ?? -1) !== 0) {
            $this->container->get('flash')->addMessage('error', 'You do not have permission to perform this action');
            return $response->withHeader('Location', '/support')->withStatus(302);
        }

        $data = $request->getParsedBody();
        $ticketId = filter_var($data['ticket_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $userId = filter_var($data['user_id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if (!$ticketId || !$userId) {
            $this->container->get('flash')->addMessage('error', 'Invalid ticket or user');
            return $response->withHeader('Location', '/support')->withStatus(302);
        }

        $db = $this->container->get('db');
        $ticketOwner = $db->selectValue('SELECT user_id FROM support_tickets WHERE id = ?', [$ticketId]);
        $newOwner = $db->selectValue('SELECT id FROM users WHERE id = ? AND status = 0', [$userId]);

        if (!$ticketOwner || !$newOwner) {
            $this->container->get('flash')->addMessage('error', 'Ticket or user not found');
            return $response->withHeader('Location', '/support')->withStatus(302);
        }

        if ((int) $ticketOwner === (int) $newOwner) {
            $this->container->get('flash')->addMessage('error', 'Ticket already belongs to this user');
            return $response->withHeader('Location', '/ticket/'.$ticketId)->withStatus(302);
        }

        try {
            $db->update('support_tickets', [
                'user_id' => $newOwner,
                'last_updated' => (new \DateTime())->format('Y-m-d H:i:s.v'),
            ], ['id' => $ticketId]);
        } catch (\Throwable $e) {
            $this->container->get('flash')->addMessage('error', 'Unable to transfer ticket');
            return $response->withHeader('Location', '/ticket/'.$ticketId)->withStatus(302);
        }

        $this->container->get('flash')->addMessage('success', 'Ticket has been transferred successfully');
        return $response->withHeader('Location', '/ticket/'.$ticketId)->withStatus(302);
    }

    public function docs(Request $request, Response $response)
    {
        $basePath = '/var/www/cp/resources/views/';
        $template = file_exists($basePath . 'admin/support/docs.custom.twig') 
                    ? 'admin/support/docs.custom.twig' 
                    : 'admin/support/docs.twig';
        return view($response, $template);
    }

    public function mediakit(Request $request, Response $response)
    {
        $basePath = '/var/www/cp/resources/views/';
        $template = file_exists($basePath . 'admin/support/mediakit.custom.twig') 
                    ? 'admin/support/mediakit.custom.twig' 
                    : 'admin/support/mediakit.twig';
        return view($response, $template);
    }
}