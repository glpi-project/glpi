<?php

/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
 * @copyright 2003-2014 by the INDEPNET Development Team.
 * @licence   https://www.gnu.org/licenses/gpl-3.0.html
 *
 * ---------------------------------------------------------------------
 *
 * LICENSE
 *
 * This file is part of GLPI.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * ---------------------------------------------------------------------
 */

use DirectoryTree\ImapEngine\FolderInterface;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\Message as ImapMessage;
use DirectoryTree\ImapEngine\MessageInterface;
use DirectoryTree\ImapEngine\Support\Str;
use Glpi\Application\View\TemplateRenderer;
use Glpi\Error\ErrorHandler;
use Glpi\Mail\Imap\Mailbox;
use LitEmoji\LitEmoji;
use Safe\Exceptions\DatetimeException;
use Safe\Exceptions\IconvException;
use Symfony\Component\Mime\Address;
use ZBateson\MailMimeParser\Header\AddressHeader;
use ZBateson\MailMimeParser\IMessage;
use ZBateson\MailMimeParser\MailMimeParser;
use ZBateson\MailMimeParser\Message\IMessagePart;
use ZBateson\MailMimeParser\Message\IMimePart;

use function Safe\file_put_contents;
use function Safe\iconv;
use function Safe\iconv_mime_decode;
use function Safe\mb_convert_encoding;
use function Safe\preg_match;
use function Safe\preg_match_all;
use function Safe\preg_replace;
use function Safe\strtotime;

/**
 * MailCollector class
 *
 * Merge with collect GLPI system after big modification in it
 *
 * modif and debug by  INDEPNET Development Team.
 * Original class ReceiveMail 1.0 by Mitul Koradia Created: 01-03-2006
 * Description: Receiving mail With Attachment
 * Email: mitulkoradia@gmail.com
 **/
class MailCollector extends CommonDBTM
{
    // Specific one
    /**
     * IMAP mailbox
     */
    private ?MailboxInterface $mailbox = null;
    /**
     * IMAP folder from which messages are collected
     */
    private ?FolderInterface $folder = null;
    /**
     * Notification subject tags used across entities, memoized for the current run.
     * @var ?string[]
     */
    private ?array $notification_subject_tags = null;
    /**
     * UID of the current message
     */
    public int $uid             = -1;
    /**
     * structure used to store files attached to a mail
     * @var ?array
     */
    public ?array $files = null;
    /**
     * structure used to store alt files attached to a mail
     */
    public array $altfiles;
    /**
     * Tag used to recognize embedded images of a mail
     */
    public array $tags = [];
    /**
     * Message to add to body to build ticket
     */
    public string $addtobody;
    /**
     * Number of fetched emails
     */
    public int $fetch_emails    = 0;
    /**
     * Maximum number of emails to fetch : default to 10
     */
    public int $maxfetch_emails = 10;
    /**
     * array of indexes -> uid for messages
     */
    public array $messages_uid    = [];
    /**
     * Max size for attached files
     */
    public int $filesize_max    = 0;

    /**
     * Flag that tells whether the body is in HTML format or not.
     */
    private bool $body_is_html   = false;

    public bool $dohistory       = true;

    public static string $rightname       = 'config';

    // Destination folder
    public const REFUSED_FOLDER  = 'refused';
    public const ACCEPTED_FOLDER = 'accepted';

    // Values for requester_field
    public const REQUESTER_FIELD_FROM = 0;
    public const REQUESTER_FIELD_REPLY_TO = 1;

    public static array $undisclosedFields = [
        'passwd',
    ];

    public array $history_blacklist = [
        'errors',
        'last_collect_date',
    ];

    public static function getTypeName($nb = 0)
    {
        return _n('Receiver', 'Receivers', $nb);
    }

    public static function getSectorizedDetails(): array
    {
        return ['config', self::class];
    }

    public static function getLogDefaultServiceName(): string
    {
        return 'setup';
    }

    public static function canCreate(): bool
    {
        return static::canUpdate();
    }


    public static function canPurge(): bool
    {
        return static::canUpdate();
    }

    public static function getAdditionalMenuLinks()
    {
        $links = [];
        if (countElementsInTable(self::getTable()) > 0) {
            $links["<i class='ti ti-list' aria-hidden='true'></i>" . __s('Not imported emails')] = "/front/notimportedemail.php";
        }
        return $links;
    }

    public function post_getEmpty()
    {
        global $CFG_GLPI;

        $this->fields['filesize_max'] = $CFG_GLPI['default_mailcollector_filesize_max'];
        $this->fields['is_active']    = 1;
    }

    /**
     * @param array $input
     * @param string $mode
     *
     * @return array|false
     */
    public function prepareInput(array $input, $mode = 'add')
    {
        if (
            $mode === 'add'
            && !array_key_exists('mail_server', $input)
            && !array_key_exists('server_type', $input)
            && isset($input['host'])
        ) {
            $config = Toolbox::parseMailServerConnectString($input['host']);
            $input['mail_server'] = $config['address'];
            $input['server_port'] = $config['port'];
            $input['server_mailbox'] = $config['mailbox'];
            $input['server_type'] = $config['type'] ? '/' . $config['type'] : '';
            $input['server_tls']         = $config['tls'] ? '/tls' : '';
            $input['server_ssl']         = $config['ssl'] ? '/ssl' : '';
            $input['server_cert'] = $config['validate-cert'] ? '/validate-cert' : '/novalidate-cert';
            $input['server_rsh']    = $config['norsh'] ? '/norsh' : '';
            $input['server_secure'] = $config['secure'] ? '/secure' : '';
            $input['server_debug']  = $config['debug'] ? '/debug' : '';
        }
        $missing_fields = [];
        if (($mode === 'add' || array_key_exists('mail_server', $input)) && empty($input['mail_server'])) {
            $missing_fields[] = __('Server');
        }
        if (($mode === 'add' || array_key_exists('server_type', $input)) && empty($input['server_type'])) {
            $missing_fields[] = __('Connection options');
        }
        if (!empty($missing_fields)) {
            Session::addMessageAfterRedirect(
                htmlescape(
                    sprintf(
                        __('Mandatory fields are not filled. Please correct: %s'),
                        implode(', ', $missing_fields)
                    )
                ),
                false,
                ERROR
            );
            return false;
        }

        if (isset($input["passwd"])) {
            if (empty($input["passwd"])) {
                unset($input["passwd"]);
            } else {
                $input["passwd"] = (new GLPIKey())->encrypt($input["passwd"]);
            }
        }

        if (isset($input['mail_server'])) {
            $input["host"] = Toolbox::constructMailServerConfig($input);
        }

        return $input;
    }

    public function prepareInputForUpdate($input)
    {
        $input = $this->prepareInput($input, 'update');
        if ($input === false) {
            return false;
        }

        if (isset($input["_blank_passwd"]) && $input["_blank_passwd"]) {
            $input['passwd'] = '';
        }

        return $input;
    }


    public function prepareInputForAdd($input)
    {
        $input = $this->prepareInput($input, 'add');
        if ($input === false) {
            return false;
        }
        return $input;
    }


    public function defineTabs($options = [])
    {

        $ong = [];
        $this->addDefaultFormTab($ong);
        $this->addStandardTab(self::class, $ong, $options);
        $this->addImpactTab($ong, $options);
        $this->addStandardTab(Log::class, $ong, $options);

        return $ong;
    }

    /**
     * Print the mailgate form
     *
     * @param $ID        integer  Id of the item to print
     * @param $options   array
     *     - target filename : where to go when done.
     *
     * @return bool item found
     **/
    public function showForm($ID, array $options = [])
    {
        // warning and no form if can't read keyfile
        $glpi_encryption_key = new GLPIKey();
        if ($glpi_encryption_key->hasReadErrors()) {
            $glpi_encryption_key->showReadErrors();

            return false;
        }

        $protocol_choices = [];
        foreach (Toolbox::getMailServerProtocols(allow_plugins_protocols: true) as $key => $protocol) {
            $protocol_choices['/' . $key] = $protocol['label'];
        }

        TemplateRenderer::getInstance()->display('pages/setup/mailcollector/setup_form.html.twig', [
            'item'              => $this,
            'protocol_choices'  => $protocol_choices,
            'uses_pop_protocol' => Toolbox::isPopMailServerConnectString((string) ($this->fields['host'] ?? '')),
        ]);
        return true;
    }

    /**
     * Display the list of folder for current connections
     *
     * @since 9.3.1
     *
     * @param string $input_id dom id where to insert folder name
     *
     * @return void
     */
    public function displayFoldersList($input_id = "")
    {
        $connected = false;
        $folders = [];
        try {
            $this->connect();
            $connected = true;
            $folders = $this->getFoldersTree($this->getMailbox()->folders()->get('*'));
        } catch (Throwable $e) {
            ErrorHandler::logCaughtException($e);
            ErrorHandler::displayCaughtExceptionMessage($e);
        }
        TemplateRenderer::getInstance()->display('pages/setup/mailcollector/folder_list.html.twig', [
            'item' => $this,
            'connected' => $connected,
            'folders' => $folders,
            'input_id' => $input_id,
        ]);
    }

    /**
     * Build the IMAP folders tree to be used in Twig context.
     *
     * @param iterable<FolderInterface> $folders Flat list of folders
     * @param string|null $parent_path Path of the parent folder (null for root folders)
     *
     * @return list<array{global_name: string, local_name: string, children: array<mixed>}>
     */
    private function getFoldersTree(iterable $folders, ?string $parent_path = null): array
    {
        $folders = is_array($folders) ? $folders : iterator_to_array($folders, false);
        $paths   = array_map(static fn(FolderInterface $folder) => $folder->path(), $folders);

        $tree = [];
        foreach ($folders as $folder) {
            $path      = $folder->path();
            $delimiter = $folder->delimiter();
            $position  = $delimiter !== '' ? strrpos($path, $delimiter) : false;
            $parent    = $position !== false ? substr($path, 0, $position) : null;
            if ($parent !== null && !in_array($parent, $paths, true)) {
                // Parent folder is not listed, display the folder at the root level.
                $parent = null;
            }

            if ($parent !== $parent_path) {
                continue;
            }

            $tree[] = [
                'global_name' => Str::fromImapUtf7($path),
                'local_name'  => $folder->name(),
                'children'    => $this->getFoldersTree($folders, $path),
            ];
        }

        return $tree;
    }

    public function rawSearchOptions()
    {
        $tab = [];

        $tab[] = [
            'id'                 => 'common',
            'name'               => __('Characteristics'),
        ];

        $tab[] = [
            'id'                 => '1',
            'table'              => $this->getTable(),
            'field'              => 'name',
            'name'               => __('Name'),
            'datatype'           => 'itemlink',
            'massiveaction'      => false,
        ];

        $tab[] = [
            'id'                 => '2',
            'table'              => $this->getTable(),
            'field'              => 'is_active',
            'name'               => __('Active'),
            'datatype'           => 'bool',
        ];

        $tab[] = [
            'id'                 => '3',
            'table'              => $this->getTable(),
            'field'              => 'host',
            'name'               => __('Connection string'),
            'massiveaction'      => false,
            'datatype'           => 'string',
        ];

        $tab[] = [
            'id'                 => '4',
            'table'              => $this->getTable(),
            'field'              => 'login',
            'name'               => __('Login'),
            'massiveaction'      => false,
            'datatype'           => 'string',
        ];

        $tab[] = [
            'id'                 => '5',
            'table'              => $this->getTable(),
            'field'              => 'filesize_max',
            'name'               => __('Maximum size of each file imported by the mails receiver'),
            'datatype'           => 'integer',
        ];

        $tab[] = [
            'id'                 => '16',
            'table'              => $this->getTable(),
            'field'              => 'comment',
            'name'               => _n('Comment', 'Comments', Session::getPluralNumber()),
            'datatype'           => 'text',
        ];

        $tab[] = [
            'id'                 => '19',
            'table'              => $this->getTable(),
            'field'              => 'date_mod',
            'name'               => __('Last update'),
            'datatype'           => 'datetime',
            'massiveaction'      => false,
        ];

        $tab[] = [
            'id'                 => '20',
            'table'              => $this->getTable(),
            'field'              => 'accepted',
            'name'               => __('Accepted mail archive folder (optional)'),
            'datatype'           => 'string',
        ];

        $tab[] = [
            'id'                 => '21',
            'table'              => $this->getTable(),
            'field'              => 'refused',
            'name'               => __('Refused mail archive folder (optional)'),
            'datatype'           => 'string',
        ];

        $tab[] = [
            'id'                 => '22',
            'table'              => $this->getTable(),
            'field'              => 'errors',
            'name'               => __('Connection errors'),
            'datatype'           => 'integer',
        ];

        $tab[] = [
            'id'                 => '23',
            'table'              => $this->getTable(),
            'field'              => 'last_collect_date',
            'name'               => __('Date of last collection'),
            'datatype'           => 'datetime',
            'massiveaction'      => false,
        ];

        return $tab;
    }


    /**
     * @param array $emails_ids
     * @param int $action
     * @param int $entity
     *
     * @return void
     */
    public function deleteOrImportSeveralEmails($emails_ids = [], $action = 0, $entity = 0)
    {
        global $DB;

        $query = [
            'FROM'   => NotImportedEmail::getTable(),
            'WHERE'  => [
                'id' => $emails_ids,
            ],
            'ORDER'  => 'mailcollectors_id',
        ];

        $todelete = [];
        foreach ($DB->request($query) as $data) {
            $todelete[$data['mailcollectors_id']][$data['messageid']] = $data;
        }

        foreach ($todelete as $mailcollector_id => $rejected) {
            $collector = new self();
            if ($collector->getFromDB($mailcollector_id)) {
                // Use refused folder in connection string
                $connect_config = Toolbox::parseMailServerConnectString($collector->fields['host']);
                $collector->fields['host'] = Toolbox::constructMailServerConfig(
                    [
                        'mail_server'   => $connect_config['address'],
                        'server_port'   => $connect_config['port'],
                        'server_type'   => !empty($connect_config['type']) ? '/' . $connect_config['type'] : '',
                        'server_ssl'    => $connect_config['ssl'] ? '/ssl' : '',
                        'server_cert'   => $connect_config['validate-cert'] ? '/validate-cert' : '/novalidate-cert',
                        'server_tls'    => $connect_config['tls'] ? '/tls' : '',
                        'server_rsh'    => $connect_config['norsh'] ? '/norsh' : '',
                        'server_secure' => $connect_config['secure'] ? '/secure' : '',
                        'server_debug'  => $connect_config['debug'] ? '/debug' : '',
                        'server_mailbox' => $collector->fields[self::REFUSED_FOLDER],
                    ]
                );

                $collector->uid          = -1;
                //Connect to the Mail Box
                try {
                    $collector->connect();
                } catch (Throwable $e) {
                    ErrorHandler::logCaughtException($e);
                    ErrorHandler::displayCaughtExceptionMessage($e);
                    continue;
                }

                foreach ($collector->getMessagesHeaders() as $uid => $message_headers) {
                    $head = $collector->getHeaders($message_headers);
                    if (isset($rejected[$head['message_id']])) {
                        if ($action == 1) {
                            $tkt = $collector->buildTicket(
                                (string) $uid,
                                $collector->fetchMessage($uid),
                                [
                                    'mailgates_id' => $mailcollector_id,
                                    'play_rules'   => false,
                                ]
                            );
                            $tkt['_users_id_requester'] = $rejected[$head['message_id']]['users_id'];
                            $tkt['entities_id']         = $entity;

                            if (!isset($tkt['tickets_id'])) {
                                // New ticket case
                                $ticket = new Ticket();
                                $ticket->add($tkt);
                            } else {
                                // Followup case
                                $fup = new ITILFollowup();

                                $fup_input = $tkt;
                                $fup_input['itemtype'] = Ticket::class;
                                $fup_input['items_id'] = $fup_input['tickets_id'];

                                $fup->add($fup_input);
                            }

                            $folder = self::ACCEPTED_FOLDER;
                        } else {
                            $folder = self::REFUSED_FOLDER;
                        }
                        //Delete email
                        if ($collector->deleteMails((string) $uid, $folder)) {
                            $rejectedmail = new NotImportedEmail();
                            $rejectedmail->delete(['id' => $rejected[$head['message_id']]['id']]);
                        }
                        // Unset managed
                        unset($rejected[$head['message_id']]);
                    }
                }

                // Email not present in mailbox
                if (count($rejected)) {
                    $clean = [
                        '<' => '',
                        '>' => '',
                    ];
                    foreach ($rejected as $id => $data) {
                        if ($action == 1) {
                            Session::addMessageAfterRedirect(
                                htmlescape(sprintf(
                                    __('Email %s not found. Impossible import.'),
                                    strtr($id, $clean)
                                )),
                                false,
                                ERROR
                            );
                        } else { // Delete data in notimportedemail table
                            $rejectedmail = new NotImportedEmail();
                            $rejectedmail->delete(['id' => $data['id']]);
                        }
                    }
                }
            }
        }
    }


    /**
     * Do collect
     *
     * @param int $mailgateID  ID of the mailgate
     * @param bool $display     display messages in MessageAfterRedirect or just return error (default 0=)
     *
     * @return string|void
     **/
    public function collect($mailgateID, $display = false)
    {
        global $CFG_GLPI;

        if ($this->getFromDB($mailgateID)) {
            $this->uid          = -1;
            $this->fetch_emails = 0;
            //Connect to the Mail Box
            try {
                $this->connect();
            } catch (Throwable $e) {
                ErrorHandler::logCaughtException($e);
                Session::addMessageAfterRedirect(
                    __s('An error occurred trying to connect to collector.') . "<br/>" . htmlescape($e->getMessage()),
                    false,
                    ERROR
                );

                // Update last collect date even if an error occurs.
                // This will prevent collectors that are constantly errored to be stuck at the begin of the
                // crontask process queue.
                $this->update([
                    'id' => $this->getID(),
                    'last_collect_date' => Session::getCurrentTime(),
                ]);

                return;
            }

            $rejected = new NotImportedEmail();
            // Clean from previous collect (from GUI, cron already truncate the table)
            $rejected->deleteByCriteria(['mailcollectors_id' => $this->fields['id']]);

            if ($this->folder !== null) {
                $maxfetch_emails  = $this->maxfetch_emails;
                $error            = 0;
                $refused          = 0;
                $alreadyseen      = 0;
                $blacklisted      = 0;
                // Get Total Number of Unread Email in mail box
                $count_messages   = $this->getTotalMails();
                $delete           = [];
                $messages         = [];

                $extra_retrieve_limit = 250;
                // Fetch only flags first, contents of messages that will not be processed are not retrieved.
                // One more message than the retrieve limit is fetched, to be able to detect that the limit is reached.
                $candidates = $this->getFolder()->messages()
                    ->oldest()
                    ->withFlags()
                    ->limit($this->maxfetch_emails + $extra_retrieve_limit + 1)
                    ->get();

                foreach ($candidates as $candidate) {
                    if ($this->fetch_emails >= $this->maxfetch_emails + $extra_retrieve_limit) {
                        // It was retrieved 250 emails more than the initial limit. It means that there were
                        // 250 email either already seen, either in error.
                        // To prevent performances issues, retrieve process is stopped here.
                        trigger_error(
                            sprintf(
                                'More than %d emails in mailbox are either already imported, either errored. To avoid a too long execution time, the retrieval of emails has been stopped after %dth email.',
                                $extra_retrieve_limit,
                                $this->fetch_emails
                            ),
                            E_USER_WARNING
                        );
                        Toolbox::logInFile(
                            'mailgate',
                            sprintf(
                                __('Emails retrieve limit reached. Check in "%s" for more details.') . "\n",
                                GLPI_LOG_DIR . '/php-errors.log'
                            )
                        );
                        break;
                    }

                    try {
                        $this->fetch_emails++;

                        // prevent loop when message is read but when it's impossible to move / delete
                        // due to mailbox problem (ie: full)
                        if ($this->fields['collect_only_unread'] && $candidate->isSeen()) {
                            $alreadyseen++;
                            $maxfetch_emails++; // allow fetching one more email, as this one will not be processed
                        } else {
                            $messages[$candidate->uid()] = $this->fetchMessage($candidate->uid());
                        }
                    } catch (Throwable $e) {
                        ErrorHandler::logCaughtException($e);
                        ErrorHandler::displayCaughtExceptionMessage($e);
                        Toolbox::logInFile(
                            'mailgate',
                            sprintf(
                                __('Message is invalid (%s). Check in "%s" for more details') . "\n",
                                $e->getMessage(),
                                GLPI_LOG_DIR . '/php-errors.log'
                            )
                        );
                        $error++;
                        $maxfetch_emails++; // allow fetching one more email, as this one will not be processed
                    }

                    if ($this->fetch_emails >= $maxfetch_emails) {
                        break;
                    }
                }

                foreach ($messages as $uid => $message) {
                    $rejinput = [
                        'mailcollectors_id' => $mailgateID,
                        'from'              => '',
                        'to'                => '',
                        'messageid'         => '',
                        'date'              => Session::getCurrentTime(),
                    ];

                    try {
                        $tkt = $this->buildTicket(
                            $uid,
                            $message,
                            [
                                'mailgates_id' => $mailgateID,
                                'play_rules'   => true,
                            ]
                        );

                        $headers = $this->getHeaders($message);

                        $requester = $this->getRequesterEmail($message);

                        if (!$tkt['_blacklisted']) {
                            $rejinput['from']              = $requester ?? '';
                            $rejinput['to']                = mb_substr($headers['to'] ?? '', 0, 255);
                            $rejinput['users_id']          = $tkt['_users_id_requester'];
                            $rejinput['subject']           = $this->cleanSubject($headers['subject']);
                            $rejinput['messageid']         = $headers['message_id'];
                        }
                    } catch (Throwable $e) {
                        $error++;
                        $this->reportMailCollectError(
                            $e,
                            $rejinput,
                            $rejected,
                            sprintf(
                                __('Error during message parsing (%s). Check in "%s" for more details'),
                                $e->getMessage(),
                                GLPI_LOG_DIR . '/php-errors.log'
                            )
                        );
                        // Move the message out of the inbox, otherwise it would be fetched again,
                        // and would fail again, on every collect.
                        $delete[$uid] = self::REFUSED_FOLDER;
                        continue;
                    }

                    $is_user_anonymous = !(isset($tkt['_users_id_requester'])
                                      && ($tkt['_users_id_requester'] > 0));
                    $is_supplier_anonymous = !(isset($tkt['_supplier_email'])
                                          && $tkt['_supplier_email']);

                    // Keep track of the mail author so we can check his
                    // notifications preferences later (glpinotification_to_myself)
                    if (isset($tkt['users_id']) && $tkt['users_id']) {
                        $_SESSION['mailcollector_user'] = $tkt['users_id'];
                    } elseif (isset($tkt['_users_id_requester_notif']['alternative_email'][0])) {
                        // Special case when we have no users_id (anonymous helpdesk)
                        // -> use the user email instead
                        $_SESSION['mailcollector_user'] = $tkt["_users_id_requester_notif"]['alternative_email'][0];
                    }

                    if (isset($tkt['_blacklisted']) && $tkt['_blacklisted']) {
                        $delete[$uid] =  self::REFUSED_FOLDER;
                        $blacklisted++;
                    } elseif (isset($tkt['_refuse_email_with_response'])) {
                        $delete[$uid] =  self::REFUSED_FOLDER;
                        $refused++;
                        try {
                            $this->sendMailRefusedResponse($requester, $tkt['name']);
                        } catch (Throwable $e) {
                            // The message was already correctly classified as refused above ;
                            // a failure to notify the sender must not be reported as a failed import.
                            ErrorHandler::logCaughtException($e);
                            Toolbox::logInFile(
                                'mailgate',
                                sprintf(
                                    __('Unable to send refused response for message from collector "%s" (%s) (%s)'),
                                    $this->fields['name'],
                                    $this->fields['host'],
                                    $e->getMessage()
                                ) . "\n"
                            );
                        }
                    } elseif (isset($tkt['_refuse_email_no_response'])) {
                        $delete[$uid] =  self::REFUSED_FOLDER;
                        $refused++;
                    } elseif (
                        isset($tkt['entities_id'])
                          && !isset($tkt['tickets_id'])
                          && ($CFG_GLPI["use_anonymous_helpdesk"]
                              || !$is_user_anonymous
                              || !$is_supplier_anonymous)
                    ) {
                        // New ticket case
                        $ticket = new Ticket();

                        if (
                            !$CFG_GLPI["use_anonymous_helpdesk"]
                            && !Profile::haveUserRight(
                                $tkt['_users_id_requester'],
                                Ticket::$rightname,
                                CREATE,
                                $tkt['entities_id']
                            )
                        ) {
                            $delete[$uid] =  self::REFUSED_FOLDER;
                            $refused++;
                            $rejinput['reason'] = NotImportedEmail::NOT_ENOUGH_RIGHTS;
                            $rejected->add($rejinput);
                        } elseif ($this->addItemFromMessage($ticket, $tkt)) {
                            $delete[$uid] =  self::ACCEPTED_FOLDER;
                        } else {
                            $error++;
                            $rejinput['reason'] = NotImportedEmail::FAILED_OPERATION;
                            $rejected->add($rejinput);
                            // Move the message out of the inbox, otherwise it would be fetched again,
                            // and would fail again, on every collect.
                            $delete[$uid] = self::REFUSED_FOLDER;
                        }
                    } elseif (
                        isset($tkt['tickets_id'])
                          && ($CFG_GLPI['use_anonymous_followups'] || !$is_user_anonymous || $tkt['_supplier_email'])
                    ) {
                        // Followup case
                        $ticket = new Ticket();
                        $ticketExist = $ticket->getFromDB($tkt['tickets_id']);
                        $fup = new ITILFollowup();

                        $fup_input = $tkt;
                        $fup_input['itemtype'] = Ticket::class;
                        $fup_input['items_id'] = $fup_input['tickets_id'];
                        unset($fup_input['tickets_id']);

                        if (
                            $ticketExist && Entity::getUsedConfig(
                                'suppliers_as_private',
                                $ticket->fields['entities_id']
                            )
                        ) {
                            // Get suppliers matching the from email
                            $suppliers = Supplier::getSuppliersByEmail(
                                $rejinput['from']
                            );

                            foreach ($suppliers as $supplier) {
                                // If the supplier is assigned to this ticket then
                                // the followup must be private
                                if (
                                    $ticket->isSupplier(
                                        CommonITILActor::ASSIGN,
                                        $supplier['id']
                                    )
                                ) {
                                    $fup_input['is_private'] = true;
                                    break;
                                }
                            }
                        }

                        if (!$ticketExist) {
                            $error++;
                            $rejinput['reason'] = NotImportedEmail::FAILED_OPERATION;
                            $rejected->add($rejinput);
                            // Move the message out of the inbox, otherwise it would be fetched again,
                            // and would fail again, on every collect.
                            $delete[$uid] = self::REFUSED_FOLDER;
                        } elseif (
                            !$CFG_GLPI['use_anonymous_followups']
                             && !$ticket->canUserAddFollowups($tkt['_users_id_requester'])
                             && !$tkt['_supplier_email']
                        ) {
                            $delete[$uid] =  self::REFUSED_FOLDER;
                            $refused++;
                            $rejinput['reason'] = NotImportedEmail::NOT_ENOUGH_RIGHTS;
                            $rejected->add($rejinput);
                        } elseif ($this->addItemFromMessage($fup, $fup_input)) {
                            $this->addObserversToExistingTicket($ticket, $tkt);
                            $delete[$uid] =  self::ACCEPTED_FOLDER;
                        } else {
                            $error++;
                            $rejinput['reason'] = NotImportedEmail::FAILED_OPERATION;
                            $rejected->add($rejinput);
                            // Move the message out of the inbox, otherwise it would be fetched again,
                            // and would fail again, on every collect.
                            $delete[$uid] = self::REFUSED_FOLDER;
                        }
                    } else {
                        if ($is_user_anonymous && !$CFG_GLPI["use_anonymous_helpdesk"]) {
                            $rejinput['reason'] = NotImportedEmail::USER_UNKNOWN;
                        } else {
                            $rejinput['reason'] = NotImportedEmail::MATCH_NO_RULE;
                        }
                        $refused++;
                        $rejected->add($rejinput);
                        $delete[$uid] =  self::REFUSED_FOLDER;
                    }

                    // Clean mail author used for notification settings
                    unset($_SESSION['mailcollector_user']);
                }

                krsort($delete);
                foreach ($delete as $uid => $folder) {
                    $this->deleteMails($uid, $folder);
                }

                $this->update([
                    'id' => $this->getID(),
                    'last_collect_date' => Session::getCurrentTime(),
                ]);

                //TRANS: %1$d, %2$d, %3$d, %4$d %5$d and %6$d are number of messages
                $msg = sprintf(
                    __('Number of messages: available=%1$d, already imported=%2$d, retrieved=%3$d, refused=%4$d, errors=%5$d, blacklisted=%6$d'),
                    $count_messages,
                    $alreadyseen,
                    $this->fetch_emails - $alreadyseen,
                    $refused,
                    $error,
                    $blacklisted
                );
                if ($display) {
                    Session::addMessageAfterRedirect(htmlescape($msg), false, ($error ? ERROR : INFO));
                } else {
                    return $msg;
                }
            } else {
                $msg = __('Could not connect to mailgate server');
                if ($display) {
                    Session::addMessageAfterRedirect(htmlescape($msg), false, ERROR);
                    GLPINetwork::addErrorMessageAfterRedirect();
                } else {
                    return $msg;
                }
            }
        } else {
            //TRANS: %s is the ID of the mailgate
            $msg = sprintf(__('Could not find mailgate %d'), $mailgateID);
            if ($display) {
                Session::addMessageAfterRedirect(htmlescape($msg), false, ERROR);
                GLPINetwork::addErrorMessageAfterRedirect();
            } else {
                return $msg;
            }
        }
    }

    /**
     * Logs an exception caught during collect() and reports the corresponding message as rejected.
     *
     * @param Throwable        $e           Caught exception
     * @param array<string, mixed> $rejinput    Input used to build the NotImportedEmail entry
     * @param NotImportedEmail $rejected    NotImportedEmail instance to add the entry to
     * @param string           $log_message Message to write to the mailgate log file
     */
    private function reportMailCollectError(Throwable $e, array $rejinput, NotImportedEmail $rejected, string $log_message): void
    {
        ErrorHandler::logCaughtException($e);
        ErrorHandler::displayCaughtExceptionMessage($e);
        Toolbox::logInFile('mailgate', $log_message . "\n");

        $rejinput['reason'] = NotImportedEmail::FAILED_OPERATION;
        try {
            $rejected->add($rejinput);
        } catch (Throwable $inner_e) {
            // Reporting itself failed (e.g. same malformed content) ; log-only to avoid letting
            // the exception escape the caller's catch block and abort the whole collect batch.
            ErrorHandler::logCaughtException($inner_e);
            Toolbox::logInFile(
                'mailgate',
                sprintf(__('Unable to report rejected email (%s)'), $inner_e->getMessage()) . "\n"
            );
        }
    }


    /**
     * Add the item (ticket or followup) corresponding to a collected message.
     *
     * Errors are caught here to prevent a single faulty message (e.g. containing a value that is
     * rejected by the DB server) to stop the whole collect process, and therefore the whole
     * mailgate crontask.
     *
     * @param CommonDBTM $item   Item to add
     * @param array<string, mixed> $input  Item fields
     *
     * @return bool
     */
    private function addItemFromMessage(CommonDBTM $item, array $input): bool
    {
        try {
            return (bool) $item->add($input);
        } catch (Throwable $e) {
            ErrorHandler::logCaughtException($e);
            ErrorHandler::displayCaughtExceptionMessage($e);
            Toolbox::logInFile(
                'mailgate',
                sprintf(
                    __('Error during message import (%s). Check in "%s" for more details') . "\n",
                    $e->getMessage(),
                    GLPI_LOG_DIR . '/php-errors.log'
                )
            );
            return false;
        }
    }

    /**
     * Add the observers computed from the To/Cc headers to an existing ticket, skipping its current actors.
     * The sender must be allowed to add followups, or be an anonymous actor of the ticket.
     *
     * @param array<string, mixed> $tkt Input built by buildTicket()
     */
    private function addObserversToExistingTicket(Ticket $ticket, array $tkt): void
    {
        $ticket_user  = new Ticket_User();
        $requester_id    = (int) $tkt['_users_id_requester'];
        $requester_email = (string) ($tkt['_users_id_requester_notif']['alternative_email'][0] ?? '');
        $sender_is_allowed = $requester_id > 0
            ? $ticket->canUserAddFollowups($requester_id)
            : $requester_email !== '' && $ticket_user->isAlternateEmailForITILObject($ticket->getID(), $requester_email);
        if (!$sender_is_allowed) {
            // Anonymous followups bypass rights checks, they must not grant access to the ticket
            return;
        }

        $observer_added = false;
        foreach ($tkt['_users_id_observer'] ?? [] as $key => $users_id) {
            $users_id = (int) $users_id;
            $email    = $tkt['_users_id_observer_notif']['alternative_email'][$key] ?? '';

            $existing_criteria = ['tickets_id' => $ticket->getID(), 'users_id' => $users_id];
            if ($users_id === 0) {
                $existing_criteria['alternative_email'] = $email;
            }
            if (countElementsInTable(Ticket_User::getTable(), $existing_criteria) > 0) {
                continue;
            }

            try {
                $observer_added = $ticket_user->add([
                    'tickets_id'        => $ticket->getID(),
                    'users_id'          => $users_id,
                    'type'              => CommonITILActor::OBSERVER,
                    'use_notification'  => $tkt['_users_id_observer_notif']['use_notification'][$key] ?? 1,
                    'alternative_email' => $email,
                    // Raised once after the loop, otherwise each recipient is notified once per new observer
                    '_disablenotif'     => true,
                ]) !== false || $observer_added;
            } catch (Throwable $e) {
                // The followup is already stored, a failed observer must not abort the whole collect batch
                ErrorHandler::logCaughtException($e);
            }
        }

        if ($observer_added && $ticket->getFromDB($ticket->getID())) {
            NotificationEvent::raiseEvent('observer_user', $ticket);
        }
    }


    /**
     * Builds and returns the main structure of the ticket to be created
     *
     * @param int|string $uid     UID of the message
     * @param IMessage   $message Message
     * @param array      $options Possible options
     *
     * @return array ticket fields
     */
    public function buildTicket($uid, IMessage $message, $options = [])
    {
        global $CFG_GLPI, $DB;

        $play_rules = (isset($options['play_rules']) && $options['play_rules']);
        $headers = $this->getHeaders($message);

        $tkt                 = [];
        $tkt['_blacklisted'] = false;
        // For RuleTickets
        $tkt['_mailgate']    = $options['mailgates_id'];
        $tkt['_uid']         = $uid;
        $tkt['_head']        = $headers;

        $createuserfromemail = $this->fields['create_user_from_email'];

        // Use mail date if it's defined
        if ($this->fields['use_mail_date'] && isset($headers['date'])) {
            $tkt['date'] = $headers['date'];
        }

        if ($this->isItilNotificationFromSelf($message)) {
            // Message was sent by current instance of GLPI.
            // Message is blacklisted to avoid infinite loop (where GLPI creates a ticket from its own notification).
            $tkt['_blacklisted'] = true;
            return $tkt;
        }

        // manage blacklist
        $blacklisted_emails   = Blacklist::getEmails();
        // Add name of the mailcollector as blacklisted
        $blacklisted_emails[] = $this->fields['name'];
        if ($headers['from'] !== null && Toolbox::inArrayCaseCompare($headers['from'], $blacklisted_emails)) {
            $tkt['_blacklisted'] = true;
            return $tkt;
        }

        // max size = 0 : no import attachments
        if ($this->fields['filesize_max'] > 0) {
            if (is_writable(GLPI_TMP_DIR)) {
                $tkt['_filename'] = $this->getAttached($message, GLPI_TMP_DIR . "/", $this->fields['filesize_max']);
                $tkt['_tag']      = $this->tags;
            } else {
                //TRANS: %s is a directory
                Toolbox::logInFile('mailgate', sprintf(__('%s is not writable'), GLPI_TMP_DIR . "/") . "\n");
            }
        }

        //  Who is the user ?
        $requester = $this->getRequesterEmail($message);

        $tkt['_users_id_requester']                              = User::getOrImportByEmail($requester, $createuserfromemail);
        $tkt["_users_id_requester_notif"]['use_notification'][0] = 1;
        // Set alternative email if user not found / used if anonymous mail creation is enable
        if (!$tkt['_users_id_requester']) {
            $tkt["_users_id_requester_notif"]['alternative_email'][0] = $requester;
        }

        // Fix author of attachment
        // Move requester to author of followup
        $tkt['users_id'] = $tkt['_users_id_requester'];

        // Add to and cc as additional observer if user found
        $ccs = $headers['ccs'];
        if (is_array($ccs) && count($ccs) && $this->getField("add_cc_to_observer")) {
            foreach ($ccs as $cc) {
                if (
                    $cc != $requester
                    && !Toolbox::inArrayCaseCompare($cc, $blacklisted_emails) // not blacklisted emails
                ) {
                    // Skip if user is anonymous and anonymous users are not allowed
                    $user_id = User::getOrImportByEmail($cc);
                    if (!$user_id && !$CFG_GLPI['use_anonymous_helpdesk']) {
                        continue;
                    }

                    $nb = (isset($tkt['_users_id_observer']) ? count($tkt['_users_id_observer']) : 0);
                    $tkt['_users_id_observer'][$nb] = $user_id;
                    $tkt['_users_id_observer_notif']['use_notification'][$nb] = 1;
                    $tkt['_users_id_observer_notif']['alternative_email'][$nb] = $cc;
                }
            }
        }

        $tos = $headers['tos'];
        if (is_array($tos) && count($tos) && $this->getField("add_to_to_observer")) {
            foreach ($tos as $to) {
                if (
                    $to != $requester
                    && !Toolbox::inArrayCaseCompare($to, $blacklisted_emails) // not blacklisted emails
                ) {
                    // Skip if user is anonymous and anonymous users are not allowed
                    $user_id = User::getOrImportByEmail($to);
                    if (!$user_id && !$CFG_GLPI['use_anonymous_helpdesk']) {
                        continue;
                    }

                    $nb = (isset($tkt['_users_id_observer']) ? count($tkt['_users_id_observer']) : 0);
                    $tkt['_users_id_observer'][$nb] = $user_id;
                    $tkt['_users_id_observer_notif']['use_notification'][$nb] = 1;
                    $tkt['_users_id_observer_notif']['alternative_email'][$nb] = $to;
                }
            }
        }

        // Auto_import
        $tkt['_auto_import']           = 1;
        // For followup : do not check users_id = login user
        $tkt['_do_not_check_users_id'] = 1;
        $body                          = $this->getBody($message);

        $tkt['name'] = $this->cleanSubject($message->getSubject() ?? '');

        $tkt['_message']  = $message;

        $tkt['content'] = $body;

        // Search for referenced item in headers
        $found_item = $this->getItemFromHeaders($message);
        if ($found_item instanceof Ticket) {
            $tkt['tickets_id'] = $found_item->fields['id'];
        }

        $tkt['_supplier_email'] = false;

        // Found ticket link
        if (isset($tkt['tickets_id'])) {
            // it's a reply to a previous ticket
            $job = new Ticket();
            $tu  = new Ticket_User();
            $st  = new Supplier_Ticket();

            $tkt['_supplier_email'] = $st->isSupplierEmail($tkt['tickets_id'], $requester);

            // Check if ticket  exists and users_id exists in GLPI
            if (
                $job->getFromDB($tkt['tickets_id'])
                && ($job->fields['status'] != CommonITILObject::CLOSED)
                && (
                    $CFG_GLPI['use_anonymous_followups']
                    || ($tkt['_users_id_requester'] > 0)
                    || $tu->isAlternateEmailForITILObject($tkt['tickets_id'], $requester)
                    || $tkt['_supplier_email']
                )
            ) {
                if ($tkt['_supplier_email']) {
                    $tkt['content'] = (
                        $this->body_is_html
                            ? htmlescape(sprintf(__('From %s'), $requester)) . '<br /><br />'
                            : sprintf(__('From %s'), $requester) . "\r\n\r\n"
                    )
                        . $tkt['content'];
                }

                $header_tag      = NotificationTargetTicket::HEADERTAG;
                $header_pattern  = $header_tag . '.*' . $header_tag;
                $footer_tag      = NotificationTargetTicket::FOOTERTAG;
                $footer_pattern  = $footer_tag . '.*' . $footer_tag;

                $has_header_line = preg_match('/' . $header_pattern . '/s', $tkt['content']);
                $has_footer_line = preg_match('/' . $footer_pattern . '/s', $tkt['content']);

                $stripped_content = null;
                if ($has_header_line && $has_footer_line) {
                    // Strip all contents between header and footer line
                    $stripped_content = preg_replace(
                        '/\s*' . $header_pattern . '.*' . $footer_pattern . '\s*/s',
                        "\r\n",
                        $tkt['content']
                    );
                } elseif ($has_header_line) {
                    // Strip all contents between header line and end of message
                    $stripped_content = preg_replace(
                        '/\s*' . $header_pattern . '.*$/s',
                        '',
                        $tkt['content']
                    );
                } elseif ($has_footer_line) {
                    // Strip all contents between begin of message and footer line
                    $stripped_content = preg_replace(
                        '/^.*' . $footer_pattern . '\s*/s',
                        '',
                        $tkt['content']
                    );
                }
                if (empty($stripped_content)) {
                    // If stripped content is empty, it means that stripping was too agressive, probably because
                    // end-user do not respect header/footer lines indications.
                    // In this case, strip only header and footer lines to ensure they will not be duplicated in next notifications.
                    $stripped_content = preg_replace(
                        '/\s*(' . $header_pattern . '|' . $footer_pattern . ')\s*/s',
                        '',
                        $tkt['content']
                    );
                }
                $tkt['content'] = trim($stripped_content);
            } else {
                // => to handle link in Ticket->post_addItem()
                $tkt['_linkedto'] = $tkt['tickets_id'];
                unset($tkt['tickets_id']);
            }
        }

        // Add message from getAttached
        if ($this->addtobody) {
            $tkt['content'] .= $this->body_is_html
                ? nl2br(htmlescape($this->addtobody))
                : $this->addtobody
            ;
        }

        //If files are present and content is html
        if (isset($this->files) && count($this->files) && $this->body_is_html) {
            $tkt['content'] = Ticket::convertContentForTicket(
                $tkt['content'],
                $this->files + $this->altfiles,
                $this->tags
            );
        }

        if (!$DB->use_utf8mb4) {
            // Replace emojis by their shortcode
            $tkt['content'] = LitEmoji::encodeShortcode($tkt['content']);
            $tkt['name']    = LitEmoji::encodeShortcode($tkt['name']);
        }

        // Clean mail content
        $tkt['content'] = $this->cleanContent($tkt['content']);

        if (!isset($tkt['tickets_id'])) {
            // Which entity ?
            //$tkt['entities_id']=$this->fields['entities_id'];
            //$tkt['Subject']= $message->subject;   // not use for the moment
            // Medium
            $tkt['urgency']  = "3";
            // No hardware associated
            $tkt['itemtype'] = "";
            // Mail request type
        } else {
            // Reopen if needed
            $tkt['add_reopen'] = 1;
        }

        $tkt['requesttypes_id'] = RequestType::getDefault('mail');

        if ($play_rules) {
            $rule_options['ticket']              = $tkt;
            $rule_options['headers']             = $this->getHeaders($message);
            $rule_options['mailcollector']       = $options['mailgates_id'];
            $rule_options['_users_id_requester'] = $tkt['_users_id_requester'];
            $rulecollection                      = new RuleMailCollectorCollection();
            $output                              = $rulecollection->processAllRules(
                [],
                [],
                $rule_options
            );

            // New ticket : compute all
            if (!isset($tkt['tickets_id'])) {
                foreach ($output as $key => $value) {
                    $tkt[$key] = $value;
                }
            } else { // Followup only copy refuse data
                $tkt['requesttypes_id'] = RequestType::getDefault('mailfollowup');
                $tobecopied = ['_refuse_email_no_response', '_refuse_email_with_response'];
                foreach ($tobecopied as $val) {
                    if (isset($output[$val])) {
                        $tkt[$val] = $output[$val];
                    }
                }
            }
        }

        return $tkt;
    }


    /**
     * Clean blacklisted content
     *
     * @since 0.85
     *
     * @param string $string text to clean
     *
     * @return string cleaned text
     **/
    public function cleanContent($string)
    {
        global $DB;

        $original = $string;

        $br_marker = '==' . mt_rand() . '==';

        // Wrap content for blacklisted items
        $cleaned_count = 0;
        $itemstoclean = [];
        $blacklisted_contents = $DB->request(['FROM' => BlacklistedMailContent::getTable()]);
        foreach ($blacklisted_contents as $data) {
            $toclean = trim($data['content']);
            if (!empty($toclean)) {
                $itemstoclean[] = str_replace(["\r\n", "\n", "\r"], $br_marker, $toclean);
            }
        }
        if (count($itemstoclean)) {
            // Replace HTML line breaks to marker
            $string = preg_replace('/<br\s*\/?>/', $br_marker, $string);

            // Replace plain text line breaks to marker if content is not html, otherwise remove them
            $string = str_replace(
                ["\r\n", "\n", "\r"],
                $this->body_is_html ? ' ' : $br_marker,
                $string
            );
            $string = str_replace($itemstoclean, '', $string, $cleaned_count);
            $string = str_replace($br_marker, $this->body_is_html ? "<br />" : "\r\n", $string);
        }

        // If no clean were done, return original string, as cleaning process may alter
        // specific contents due to removal of newlines (can break "<pre>" contents for instance).
        // FIXME: Find a way to clean without removing newlines on legitimate content.
        return $cleaned_count > 0 ? $string : $original;
    }


    /**
     * Strip out unwanted/unprintable characters from the subject
     *
     * @param string $text text to clean
     *
     * @return string clean text
     **/
    public function cleanSubject($text)
    {
        $text = str_replace("=20", "\n", $text);

        if (!mb_check_encoding($text, 'UTF-8')) {
            // Subject may contain invalid UTF-8 sequences, that would be rejected by the DB server.
            // See https://github.com/glpi-project/glpi/issues/25325
            $text = iconv($this->detectCharset($text), 'UTF-8', $text);
        }

        return mb_substr($text, 0, 255, 'UTF-8');
    }


    /**
     * Connect to the mail box
     *
     * @return void
     */
    public function connect()
    {
        $config = Toolbox::parseMailServerConnectString($this->fields['host']);

        $mailbox_config = Mailbox::buildConfig(
            $config,
            (string) $this->fields['login'],
            (string) (new GLPIKey())->decrypt($this->fields['passwd'])
        );

        try {
            $mailbox = Toolbox::getMailServerMailboxInstance($config['type'], $mailbox_config);
            if ($mailbox === null) {
                throw new Exception(sprintf(__('Unsupported mail server type:%s.'), $config['type']));
            }
            $mailbox->connect();

            $folder_name = !empty($config['mailbox']) ? $config['mailbox'] : 'INBOX';
            $folder = $mailbox->folders()->find($folder_name);
            if ($folder === null) {
                throw new RuntimeException(sprintf('Folder "%s" not found.', $folder_name));
            }

            $this->mailbox = $mailbox;
            $this->folder  = $folder;
            if ($this->fields['errors'] > 0) {
                $this->update([
                    'id'     => $this->getID(),
                    'errors' => 0,
                ]);
            }
        } catch (Throwable $e) {
            $this->update([
                'id'     => $this->getID(),
                'errors' => ($this->fields['errors'] + 1),
            ]);
            // Any errors will cause an Exception.
            throw $e;
        }
    }


    /**
     * Get extra headers
     *
     * @param IMessage $message Message
     *
     * @return array
     **/
    public function getAdditionnalHeaders(IMessage $message)
    {
        $head   = [];

        foreach ($message->getAllHeaders() as $header) {
            // is line with additional header?
            $key = $header->getName();
            $value = $this->decodeHeaderValue($header->getRawValue());
            if (
                preg_match("/^X-/i", $key)
                || preg_match("/^Auto-Submitted/i", $key)
                || preg_match("/^Received/i", $key)
            ) {
                $key = Toolbox::strtolower($key);
                if (!isset($head[$key])) {
                    $head[$key] = '';
                } else {
                    $head[$key] .= "\n";
                }
                $head[$key] .= trim($value);
            }
        }

        return $head;
    }


    /**
     * Get full headers infos from particular mail
     *
     * @param IMessage $message Message
     *
     * @return array Associative array with following keys
     *                subject   => Subject of Mail
     *                to        => To Address of that mail
     *                toOth     => Other To address of mail
     *                toNameOth => To Name of Mail
     *                from      => From address of mail
     *                fromName  => Form Name of Mail
     **/
    public function getHeaders(IMessage $message)
    {

        $sender_email = $this->getEmailFromHeader($message, 'from');

        $to = $this->getEmailFromHeader($message, 'to');

        $reply_to_addr = $this->getEmailFromHeader($message, 'reply-to');

        $date = null;
        $date_value = $this->getHeaderValue($message, 'date');
        if ($date_value !== null) {
            try {
                $date = date("Y-m-d H:i:s", strtotime($date_value));
            } catch (DatetimeException) {
                //wrong date, ignoring
            }
        }

        // Construct to and cc arrays
        $tos = array_map(
            static fn(string $email) => Toolbox::strtolower($email),
            $this->getEmailsFromHeader($message, 'to')
        );
        // Use the whole recipients list (not just the first one) so that rule criteria
        // matching against the "To" address work regardless of the recipient's position.
        if ($tos !== []) {
            $to = implode(', ', $tos);
        }

        $ccs = array_map(
            static fn(string $email) => Toolbox::strtolower($email),
            $this->getEmailsFromHeader($message, 'cc')
        );

        // secu on subject setting
        $subject = $message->getSubject() ?? '';

        $message_id = $this->getMessageIdFromHeaders($message);
        if ($message_id === null) {
            $raw_headers = array_map(
                static fn(array $header) => $header[0] . ': ' . $header[1],
                $message->getRawHeaders()
            );
            $message_id = 'MISSING_ID_' . sha1(implode("\r\n", $raw_headers));
        }

        $mail_details = [
            'from'       => $sender_email !== null ? Toolbox::strtolower($sender_email) : null,
            'subject'    => $subject,
            'reply-to'   => $reply_to_addr !== null ? Toolbox::strtolower($reply_to_addr) : null,
            'to'         => $to !== null ? Toolbox::strtolower($to) : null,
            'message_id' => $message_id,
            'tos'        => $tos,
            'ccs'        => $ccs,
            'date'       => $date,
        ];

        $optional_headers = [
            'references'  => 'references',
            'in_reply_to' => 'in-reply-to',
            'threadtopic' => 'thread-topic',
            'threadindex' => 'thread-index',
        ];
        foreach ($optional_headers as $key => $header_name) {
            $value = $this->getHeaderValue($message, $header_name);
            if ($value !== null) {
                $mail_details[$key] = $value;
            }
        }

        //Add additional headers in X-
        foreach ($this->getAdditionnalHeaders($message) as $header => $value) {
            $mail_details[$header] = $value;
        }

        return $mail_details;
    }


    /**
     * Number of entries in the mailbox
     *
     * @return int
     **/
    public function getTotalMails()
    {
        return $this->getFolder()->messages()->count();
    }


    /**
     * Recursivly get attached documents
     * Result is stored in $this->files
     *
     * @param IMessagePart $part     Message part
     * @param string       $path     Temporary path
     * @param int          $maxsize  Maximum size of document to be retrieved
     * @param ?string      $subject  Message subject
     * @param string       $subpart  Subpart index (used in document filenames)
     *
     * @return void
     **/
    private function getRecursiveAttached(IMessagePart $part, $path, $maxsize, $subject, $subpart = "")
    {
        if ($part instanceof IMimePart && $part->isMultiPart()) {
            foreach (array_values($this->getLeafParts($part)) as $index => $mypart) {
                $this->getRecursiveAttached(
                    $mypart,
                    $path,
                    $maxsize,
                    $subject,
                    ($subpart ? $subpart . "." : "") . ($index + 1)
                );
            }
        } else {
            if (!$part instanceof IMimePart || $part->getHeader('content-type') === null) {
                return; // Ignore attachements with no content-type
            }
            $content_type = $part->getContentType();

            if ($part->getHeader('content-disposition') === null && preg_match('/^text\/.+/', $content_type)) {
                // Ignore attachements with no content-disposition only if they corresponds to a text part.
                // Indeed, some mail clients (like some Outlook versions) does not set any content-disposition
                // header on inlined images.
                return;
            }

            // fix monoparted mail
            if ($subpart == "") {
                $subpart = 1;
            }

            // Try to get filename from Content-Disposition header, then from Content-Type header
            $filename = $part->getHeaderParameter('content-disposition', 'filename') ?? '';
            if ($filename === '') {
                $filename = $part->getHeaderParameter('content-type', 'name') ?? '';
            }

            $filename_matches = [];
            if (
                preg_match("/^(?<encoding>.*)''(?<value>.*)$/", $filename, $filename_matches)
                && in_array(strtoupper($filename_matches['encoding']), array_map('strtoupper', mb_list_encodings()))
            ) {
                // Filename is in RFC5987 format: UTF-8''urlencodedfilename.ext
                // First, urldecode it, then convert if into UTF-8 if needed.
                $filename = urldecode($filename_matches['value']);
                $encoding = strtoupper($filename_matches['encoding']);
                if ($encoding !== 'UTF-8') {
                    $filename = mb_convert_encoding($filename, 'UTF-8', $encoding);
                }
            }

            // part come without correct filename in headers - generate trivial one
            // (inline images case for example)
            if ((empty($filename) || !Document::isValidDoc($filename))) {
                $tmp_filename = "doc_$subpart." . str_replace('image/', '', $content_type);
                if (Document::isValidDoc($tmp_filename)) {
                    $filename = $tmp_filename;
                }
            }

            // Embeded email comes without filename - try to get "Subject:" or generate trivial one
            if (empty($filename)) {
                if ($subject !== null) {
                    $filename = "msg_{$subpart}_" . Toolbox::slugify($subject) . ".EML";
                } else {
                    $filename = "msg_$subpart.EML"; // default trivial one :)!
                }
            }

            $filename = Toolbox::filename($filename);

            //try to avoid conflict between inline image and attachment
            while (in_array($filename, $this->files)) {
                $info = new SplFileInfo($filename);
                $extension  = $info->getExtension();
                $basename = $info->getBaseName($extension == '' ? '' : '.' . $extension);

                //replace basename with basename_(num) by basename_(num+1)
                $matches = [];
                if (preg_match("/(.*)_([0-9]+)$/", $basename, $matches)) {
                    //replace basename with basename_(num) by basename_(num+1)
                    $filename = $matches[1] . '_' . ((int) $matches[2] + 1);
                } else {
                    $filename .= '_2';
                }

                if ($extension != '') {
                    $filename .= ".$extension";
                }
            }

            $contents = $this->getDecodedContent($part);
            $size     = strlen($contents);

            if ($size > $maxsize) {
                $this->addtobody .= "\n\n" . sprintf(
                    __('%1$s: %2$s'),
                    __('Too large attached file'),
                    sprintf(
                        __('%1$s (%2$s)'),
                        $filename,
                        Toolbox::getSize($size)
                    )
                );
                return;
            }

            if (!Document::isValidDoc($filename)) {
                //TRANS: %1$s is the filename and %2$s its mime type
                $this->addtobody .= "\n\n" . sprintf(
                    __('%1$s: %2$s'),
                    __('Invalid attached file'),
                    sprintf(
                        __('%1$s (%2$s)'),
                        $filename,
                        $content_type
                    )
                );
                return;
            }

            if (file_put_contents($path . $filename, $contents)) {
                $this->files[$filename] = $filename;

                // If embeded image, we add a tag
                $mime = Toolbox::getMime($path . $filename);
                if (preg_match('@image/.+@', $mime)) {
                    end($this->files);
                    $tag = Rule::getUuid();
                    $this->tags[$filename]  = $tag;

                    // Link file based on Content-ID header
                    $content_id = $part->getContentId();
                    if ($content_id !== null) {
                        $clean = ['<' => '',
                            '>' => '',
                        ];
                        $this->altfiles[strtr($content_id, $clean)] = $filename;
                    }
                }
            }
        }
    }


    /**
     * Get attached documents in a mail
     *
     * @param IMessage $message Message
     * @param string   $path    Temporary path
     * @param int      $maxsize Maximaum size of document to be retrieved
     *
     * @return array containing extracted filenames in file/_tmp
     **/
    public function getAttached(IMessage $message, $path, $maxsize)
    {
        $this->files     = [];
        $this->altfiles  = [];
        $this->addtobody = "";

        $this->getRecursiveAttached($message, $path, $maxsize, $message->getSubject());

        return $this->files;
    }


    /**
     * Get The actual mail content from this mail
     *
     * @param IMessage $message Message
     *
     * @return string
     **/
    public function getBody(IMessage $message)
    {
        $content = null;

        $parts = !$message->isMultiPart()
         ? [$message]
         : $this->getLeafParts($message);

        foreach ($parts as $part) {
            // Per rfc 2045 (MIME Part One: Format of Internet Message Bodies), the default content type for Internet mail is text/plain.
            $content_type = strtolower($part->getContentType('text/plain'));
            if ($content_type === 'text/html') {
                $this->body_is_html = true;
                $raw_content = $this->getDecodedContent($part);

                $content = '';

                // Extract everything located prior to doctype/html declaration
                $html_opening_matches = [];
                if (preg_match('/(<!doctype|<html)/uis', $raw_content, $html_opening_matches, PREG_OFFSET_CAPTURE) === 1) {
                    // Regex offset is in bytes, not in chars, and must be converted for unicode support
                    $html_opening_pos = mb_strlen(substr($raw_content, 0, $html_opening_matches[1][1] ?? 0));

                    $content .= mb_substr(
                        $raw_content,
                        0,
                        $html_opening_pos
                    );
                }

                // Extract everything located inside the body
                $body_opening_matches = [];
                $body_closing_matches = [];
                if (
                    preg_match('/(<body[^>]*>)/uis', $raw_content, $body_opening_matches, PREG_OFFSET_CAPTURE) === 1
                    && preg_match('/(<\/body>)/uis', $raw_content, $body_closing_matches, PREG_OFFSET_CAPTURE) === 1
                    && ($body_closing_matches[1][1] ?? 0) > ($body_opening_matches[1][1] ?? 0)
                ) {
                    // Regex offset is in bytes, not in chars, and must be converted for unicode support
                    $body_opening_pos = mb_strlen(substr($raw_content, 0, $body_opening_matches[1][1] ?? 0));
                    $body_closing_pos = mb_strlen(substr($raw_content, 0, $body_closing_matches[1][1] ?? 0));

                    $body_content_start_pos = $body_opening_pos + mb_strlen($body_opening_matches[1][0] ?? '');
                    $body_content_end_pos   = $body_closing_pos;

                    $content .= mb_substr(
                        $raw_content,
                        $body_content_start_pos,
                        $body_content_end_pos - $body_content_start_pos
                    );
                }

                // Extract everything located after the html closing tag
                $html_closing_matches = [];
                if (preg_match('/(<\/html>)/uis', $raw_content, $html_closing_matches, PREG_OFFSET_CAPTURE) === 1) {
                    // Regex offset is in bytes, not in chars, and must be converted for unicode support
                    $html_closing_pos = mb_strlen(substr($raw_content, 0, $html_closing_matches[1][1] ?? 0));

                    $content .= mb_substr(
                        $raw_content,
                        $html_closing_pos + mb_strlen($html_closing_matches[1][0] ?? ''),
                        null
                    );
                }

                // If we have extracted content, use it, otherwise fallback to original
                if (trim($content) === '') {
                    $content = $raw_content;
                }

                // Strip <style> and <script> tags located in HTML body.
                // They could be neutralized by RichText::getSafeHtml(), but their content would be displayed,
                // and end-user would probably prefer having them completely removed.
                $content = preg_replace(
                    [
                        '/<style[^>]*>.*?<\/style>/s',
                        '/<script[^>]*>.*?<\/script>/s',
                    ],
                    '',
                    $content
                );

                // Strip IE/Outlook conditional code.
                // Strip commented conditional code (`<!--[if lte mso 9]>...<![endif]-->`) contents that
                // is not supposed to be visible outside Outlook/IE context.
                $content = preg_replace('/<!--\[if\s+[^\]]+\]>.*?<!\[endif\]-->/s', '', $content);
                // Preserve uncommented conditional code (`<![if !supportLists]>...<![endif]>`) contents that
                // is supposed to be visible outside Outlook/IE context.
                $content = preg_replace('/<!\[if\s+[^\]]+\]>(.*?)<!\[endif\]>/s', '$1', $content);

                // Strip namespaced tags.
                $content = preg_replace('/<\w+:\w+>.*?<\/\w+:\w+>/s', '', $content);

                // do not check for text part if we found html one.
                break;
            }
            if ($content_type === 'text/plain' && $content === null) {
                $this->body_is_html = false;
                $content = $this->getDecodedContent($part);
            }
        }

        $content = $content === null
         ? ''
         : rtrim($content); // Remove extra ending spaces

        return $content;
    }


    /**
     * Delete mail from that mail box
     *
     * @param int|string $uid mail UID
     * @param string $folder Folder to move (delete if empty) (default '')
     *
     * @return bool
     **/
    public function deleteMails($uid, $folder = '')
    {

        $uid = (int) $uid;

        if (!empty($folder) && isset($this->fields[$folder]) && !empty($this->fields[$folder])) {
            try {
                $this->moveMessage($uid, Str::toImapUtf7($this->fields[$folder]));
                return true;
            } catch (Throwable $e) {
                global $PHPLOGGER;
                $PHPLOGGER->error(
                    sprintf(
                        'Invalid configuration for %1$s folder in receiver %2$s',
                        $folder,
                        $this->getName()
                    ),
                    ['exception' => $e]
                );
            }
        }
        $this->getFolder()->messages()->destroy($uid, expunge: true);
        return true;
    }

    /**
     * Get the connected mailbox.
     */
    private function getMailbox(): MailboxInterface
    {
        if ($this->mailbox === null) {
            throw new LogicException('Mailbox is not connected.');
        }

        return $this->mailbox;
    }

    /**
     * Get the folder from which messages are collected.
     */
    private function getFolder(): FolderInterface
    {
        if ($this->folder === null) {
            throw new LogicException('Mailbox is not connected.');
        }

        return $this->folder;
    }

    /**
     * Move a message to another folder.
     *
     * @param int    $uid    Message UID
     * @param string $target Target folder path, encoded in UTF7-IMAP
     */
    private function moveMessage(int $uid, string $target): void
    {
        $this->getFolder()->select(true);

        $connection = $this->getMailbox()->connection();
        if (in_array('MOVE', $this->getMailbox()->capabilities(), true)) {
            $connection->move($target, $uid);
            return;
        }

        // Fallback on copy + delete for servers that do not support the MOVE extension.
        $connection->copy($target, $uid);
        $this->getFolder()->messages()->destroy($uid, expunge: true);
    }

    /**
     * Iterate over all messages of the collected folder, parsed from their headers only.
     *
     * @return Generator<int, IMessage> Messages parsed from their headers, indexed by UID
     */
    private function getMessagesHeaders(): Generator
    {
        // Messages bodies are not fetched, and messages flags are not altered.
        $messages = $this->getFolder()->messages()
            ->oldest()
            ->withHeaders()
            ->leaveUnread()
            ->get();

        foreach ($messages as $message) {
            yield $message->uid() => self::parseMessage($message);
        }
    }

    /**
     * Fetch and parse the message corresponding to the given UID, then mark it as read.
     *
     * @param int $uid Message UID
     *
     * @return IMessage
     */
    private function fetchMessage(int $uid): IMessage
    {
        // Contents are fetched without altering the message flags.
        $message = $this->getFolder()->messages()
            ->withHeaders()
            ->withBody()
            ->leaveUnread()
            ->find($uid);

        if ($message === null) {
            throw new RuntimeException(sprintf('Message "%d" not found.', $uid));
        }

        $parsed_message = self::parseMessage($message);

        // Message is marked as read only once it has been retrieved and parsed successfully.
        // Otherwise, a message in error would be left in the mailbox with the `\Seen` flag,
        // and would then be ignored by collectors that only collect unread messages.
        $message->markRead();

        return $parsed_message;
    }

    /**
     * Parse the given message.
     *
     * @param MessageInterface|string $message IMAP message, or raw message contents
     *
     * @return IMessage
     */
    public static function parseMessage(MessageInterface|string $message): IMessage
    {
        if ($message instanceof ImapMessage) {
            // Use exact headers and body contents, the string representation of the message is trimmed.
            $message = $message->head() . $message->body();
        }

        return (new MailMimeParser())->parse((string) $message, false);
    }

    /**
     * Get the leaf parts (i.e. non multipart parts) of the given multipart part.
     *
     * @param IMimePart $part
     *
     * @return IMessagePart[]
     */
    private function getLeafParts(IMimePart $part): array
    {
        return $part->getAllParts(
            static fn(IMessagePart $mypart) => !($mypart instanceof IMimePart && $mypart->isMultiPart())
        );
    }


    /**
     * Cron action on mailgate : retrieve mail and create tickets
     *
     * @param CronTask $task
     *
     * @return int -1 : done but not finish 1 : done with success
     **/
    public static function cronMailgate($task)
    {
        global $DB;

        NotImportedEmail::deleteLog();
        $iterator = $DB->request([
            'FROM'   => 'glpi_mailcollectors',
            'WHERE'  => ['is_active' => 1],
            'ORDER'  => 'last_collect_date ASC',
            'LIMIT'  => 100,
        ]);

        $max = $task->fields['param'];

        if (count($iterator) > 0) {
            $mc = new self();

            foreach ($iterator as $data) {
                $mc->maxfetch_emails = $max;

                $task->log("Collect mails from " . $data["name"] . " (" . $data["host"] . ")\n");
                try {
                    $message = $mc->collect($data["id"]);
                } catch (Throwable $e) {
                    ErrorHandler::logCaughtException($e);

                    // Update last collect date even if an error occurs.
                    // This will prevent collectors that are constantly errored to be stuck at the begin of the
                    // crontask process queue, and therefore to prevent other collectors to be processed.
                    $mc->update([
                        'id'                => $data['id'],
                        'last_collect_date' => Session::getCurrentTime(),
                    ]);

                    $message = sprintf(
                        __('Error during mails collect (%s). Check in "%s" for more details'),
                        $e->getMessage(),
                        GLPI_LOG_DIR . '/php-errors.log'
                    );
                }

                $task->addVolume($mc->fetch_emails);
                $task->log("$message\n");

                $max -= $mc->fetch_emails;

                if ($max === 0) {
                    break;
                }
            }
        }

        if ($max == $task->fields['param']) {
            return 0; // Nothing to do
        } elseif ($max === 0 || count($iterator) < countElementsInTable('glpi_mailcollectors', ['is_active' => 1])) {
            return -1; // still messages to retrieve
        }

        return 1; // done
    }


    /**
     * @param string $name
     *
     * @return array|void
     */
    public static function cronInfo($name)
    {

        switch ($name) {
            case 'mailgate':
                return [
                    'description' => __('Retrieve email (Mails receivers)'),
                    'parameter'   => __('Number of emails to process'),
                ];

            case 'mailgateerror':
                return ['description' => __('Send alarms on receiver errors')];
        }
    }


    /**
     * Send Alarms on mailgate errors
     *
     * @param CronTask $task for log
     *
     * @return int
     */
    public static function cronMailgateError($task)
    {
        global $CFG_GLPI, $DB;

        if (!$CFG_GLPI["use_notifications"]) {
            return 0;
        }
        $cron_status   = 0;

        $iterator = $DB->request([
            'FROM'   => 'glpi_mailcollectors',
            'WHERE'  => [
                'errors'    => ['>', 0],
                'is_active' => 1,
            ],
        ]);

        $items = [];
        foreach ($iterator as $data) {
            $items[$data['id']]  = $data;
        }

        if (count($items)) {
            if (NotificationEvent::raiseEvent('error', new self(), ['items' => $items])) {
                $cron_status = 1;
                if ($task) {
                    $task->setVolume(count($items));
                }
            }
        }
        return $cron_status;
    }

    /**
     * Get system information
     *
     * @return array
     * @phpstan-return array{label: string, content: string}
     */
    public function getSystemInformation()
    {
        global $CFG_GLPI, $DB;

        // No need to translate, this part always display in english (for copy/paste to forum)
        $content = 'Way of sending emails: ';
        switch ($CFG_GLPI['smtp_mode']) {
            case MAIL_MAIL:
                $content .= 'PHP';
                break;

            case MAIL_SMTP:
            case MAIL_SMTPSSL:
            case MAIL_SMTPTLS:
                $content .= 'SMTP';
                break;

            case MAIL_SMTPOAUTH:
                $content .= 'SMTP+OAUTH';
                break;
        }
        if ($CFG_GLPI['smtp_mode'] != MAIL_MAIL) {
            $mailer = new GLPIMailer();
            $content .= sprintf('(%s)', $mailer::buildDsn(false));
        }

        $collectors = $DB->request(['FROM' => self::getTable()]);
        foreach ($collectors as $mc) {
            $content .= "\nName: '" . $mc['name'] . "'";
            $content .= "\n\tActive: " . ($mc['is_active'] ? "Yes" : "No");

            $content .= "\n\tServer: '" . $mc['host'] . "'";
            $content .= "\n\tLogin: '" . $mc['login'] . "'";
            $content .= "\n\tPassword: " . (empty($mc['passwd']) ? "No" : "Yes");
        }

        return [
            'label' => 'Notifications',
            'content' => $content,
        ];
    }


    /**
     * @param string $to        (default '')
     * @param string $subject   (default '')
     *
     * @return void
     */
    public function sendMailRefusedResponse($to = '', $subject = '')
    {
        global $CFG_GLPI;

        $mmail = new GLPIMailer();
        $mail = $mmail->getEmail();
        $mail->getHeaders()->addTextHeader('Auto-Submitted', 'auto-replied');
        $mail->from(new Address($CFG_GLPI["admin_email"], $CFG_GLPI["admin_email_name"]));
        $mail->to($to);
        // Normalized header, no translation
        $mail->subject('Re: ' . $subject);

        $signature = trim($CFG_GLPI["mailing_signature"]);
        $mail->text(
            __("Your email could not be processed.\nIf the problem persists, contact the administrator")
             . (!empty($signature) ? "\n-- \n" . $signature : '')
        );

        $mmail->send();
    }

    /**
     * @return void
     * @used-by templates/components/search/controls.html.twig
     */
    public static function showSearchStatusArea()
    {
        $errors  = getAllDataFromTable(self::getTable(), ['errors' => ['>', 0]]);
        $collector = new self();
        $servers = [];
        if (count($errors)) {
            foreach ($errors as $data) {
                $collector->getFromDB($data['id']);
                $servers[] = [
                    'link' => htmlescape($collector->getLinkURL()),
                    'name' => htmlescape($collector->getName(['complete' => true])),
                ];
            }
        }

        if (count($servers)) {
            $server_links = implode(' ', array_map(
                static fn($v) => '<a class="btn btn-sm btn-ghost-danger align-baseline" href="' . $v['link'] . '">' . $v['name'] . '</a>',
                $servers
            ));
            TemplateRenderer::getInstance()->display(
                'components/search/status_area.html.twig',
                [
                    'status_message' => sprintf(__s('Receivers in error: %s'), $server_links),
                ]
            );
        }
    }


    /**
     * Count collectors
     *
     * @param bool $active Count active only, defaults to false
     *
     * @return int
     */
    public static function countCollectors($active = false)
    {
        global $DB;

        $criteria = [
            'COUNT'  => 'cpt',
            'FROM'   => 'glpi_mailcollectors',
        ];

        if (true === $active) {
            $criteria['WHERE'] = ['is_active' => 1];
        }

        $result = $DB->request($criteria)->current();

        return (int) $result['cpt'];
    }

    /**
     * Count active collectors
     *
     * @return int
     */
    public static function countActiveCollectors()
    {
        return self::countCollectors(true);
    }

    /**
     * Try to retrieve an existing item from references in message headers.
     * References corresponds to original MessageId sent by GLPI.
     *
     * @param IMessage $message
     *
     * @since 9.5.4
     *
     * @return CommonDBTM|null
     */
    public function getItemFromHeaders(IMessage $message): ?CommonDBTM
    {
        if ($this->isResponseToMessageSentByAnotherGlpi($message)) {
            return null;
        }

        foreach (['in-reply-to', 'references'] as $header_name) {
            $header_value = $this->getHeaderValue($message, $header_name);
            if ($header_value === null) {
                continue;
            }

            $matches = $this->extractValuesFromRefHeader($header_value);
            if ($matches !== null) {
                $itemtype = $matches['itemtype'];
                $items_id = $matches['items_id'];

                // Handle old format MessageId where itemtype was not in header
                if (empty($itemtype) && !empty($items_id)) {
                    $itemtype = Ticket::class;
                }

                if (empty($itemtype) || !class_exists($itemtype) || !is_a($itemtype, CommonDBTM::class, true)) {
                    // itemtype not found or invalid
                    continue;
                }
                $item = new $itemtype();
                if (!empty($items_id) && $item->getFromDB($items_id)) {
                    return $item;
                }
            }
        }

        // Check in subject
        $subject = $message->getSubject();
        if ($subject !== null) {

            $ticket = new Ticket();

            // GLPI prefixes ITIL notification subjects with `[<tag> #<id>]`, where the
            // id is zero-padded to at least 7 digits and always preceded by a space
            // (see NotificationTargetCommonITILObject::getSubjectPrefix()). Requiring
            // that shape prevents foreign references such as `[Ticket#123]` from being
            // mistaken for a ticket id.
            if (preg_match_all('/\[([^\]]*)\s#(\d{7,})\]/', $subject, $matches, PREG_SET_ORDER) > 0) {
                $candidate = null;
                if (count($matches) === 1) {
                    // Single match: trust it, even if the entity tag has been edited
                    // since the notification was sent.
                    $candidate = $matches[0][2];
                } else {
                    // Multiple matches: prefer the one whose prefix matches a known
                    // notification subject tag, and fall back to the last match.
                    $known_tags = $this->getNotificationSubjectTags();
                    foreach ($matches as $match) {
                        // Keep the last seen id as fallback, but stop as soon as a
                        // known notification subject tag is found.
                        $candidate = $match[2];
                        if (in_array(trim($match[1]), $known_tags, true)) {
                            break;
                        }
                    }
                }

                if ($candidate !== null && $ticket->getFromDB($candidate)) {
                    return $ticket;
                }
            }
        }

        return null;
    }

    /**
     * Get the notification subject tags (`[<tag> #<id>]`) configured across the
     * entities, plus the default `GLPI` tag. Computed once per collector instance.
     *
     * @return string[]
     */
    private function getNotificationSubjectTags(): array
    {
        if ($this->notification_subject_tags === null) {
            /** @var DBmysql $DB */
            global $DB;

            $tags = ['GLPI'];
            $iterator = $DB->request([
                'SELECT'   => 'notification_subject_tag',
                'DISTINCT' => true,
                'FROM'     => Entity::getTable(),
                'WHERE'    => ['notification_subject_tag' => ['<>', '']],
            ]);
            foreach ($iterator as $row) {
                $tags[] = trim((string) $row['notification_subject_tag']);
            }

            $this->notification_subject_tags = array_values(array_unique(array_filter($tags)));
        }

        return $this->notification_subject_tags;
    }

    /**
     * Retrieve the message ID from headers.
     * If multiple matching headers are found, the first one named exactly `Message-ID` is preferred.
     * @param IMessage $message
     * @return string|null
     */
    private function getMessageIdFromHeaders(IMessage $message): ?string
    {
        $message_id_headers = array_values($message->getAllHeadersByName('message-id'));
        if ($message_id_headers === []) {
            return null;
        }

        // Some systems may send a non-standard `MessageId` header along with the `Message-ID` one.
        $message_id_header = $message_id_headers[0];
        foreach ($message_id_headers as $header) {
            if (strcasecmp($header->getName(), 'Message-ID') === 0) {
                $message_id_header = $header;
                break;
            }
        }

        $message_id = $this->decodeHeaderValue($message_id_header->getRawValue());
        if ($message_id === '') {
            return null;
        }
        if (preg_match('/^<.*>$/', $message_id) !== 1) {
            $message_id = '<' . $message_id . '>';
        }

        return $message_id;
    }

    /**
     * Check if message was sent by current instance of GLPI and corresponds to a notification related to an ITIL object.
     */
    private function isItilNotificationFromSelf(IMessage $message): bool
    {
        $message_id = $this->getMessageIdFromHeaders($message);
        if ($message_id === null) {
            // Messages sent by GLPI now have always a message-id header.
            return false;
        }

        $matches = $this->extractValuesFromRefHeader($message_id);

        if ($matches === null) {
            // message-id header does not match GLPI format.
            return false;
        }

        if (!is_a($matches['itemtype'], CommonITILObject::class, true)) {
            return false;
        }

        $uuid = $matches['uuid'];
        if ($uuid === null) {
            // message-id corresponds to old format, without uuid.
            // We assume that in most environments this message have been sent by this instance of GLPI,
            // as only one instance of GLPI will be installed.
            return true;
        }

        return $matches['uuid'] === Config::getUuid('notification');
    }

    /**
     * Check if message is a response to a message sent by another Glpi instance.
     * Responses to GLPI messages should contains a InReplyTo or a References header
     * that matches the MessageId from original message.
     *
     * @param IMessage $message
     *
     * @since 10.0.0
     *
     * @return bool
     */
    public function isResponseToMessageSentByAnotherGlpi(IMessage $message): bool
    {
        $has_uuid_from_another_glpi = false;
        $has_uuid_from_current_glpi = false;
        foreach (['in-reply-to', 'references'] as $header_name) {
            $header_value = $this->getHeaderValue($message, $header_name);
            if ($header_value === null) {
                continue;
            }
            $matches = $this->extractValuesFromRefHeader($header_value);
            if ($matches !== null) {
                if (empty($matches['uuid'])) {
                    continue;
                }
                if ($matches['uuid'] == Config::getUuid('notification')) {
                    $has_uuid_from_current_glpi = true;
                } elseif ($matches['uuid'] != Config::getUuid('notification')) {
                    $has_uuid_from_another_glpi = true;
                }
            }
        }

        // Matches if one of following conditions matches:
        // - no UUID found matching current GLPI instance;
        // - at least one unknown UUID.
        return !$has_uuid_from_current_glpi && $has_uuid_from_another_glpi;
    }

    /**
     * Extract information from a `Message-Id` or `Reference` header.
     * Headers mays contains `uuid`, `itemtype`, `items_id` and `event` values.
     *
     * @see NotificationTarget::getMessageIdForEvent()
     *
     * @param string $header
     *
     * @return array|null
     */
    private function extractValuesFromRefHeader(string $header): ?array
    {
        // Message-Id generated in GLPI >= 10.0.7
        // - without related item:                  GLPI_{$uuid}/{$event}.{$time}.{$rand}@{$uname}
        // - with related item (reference event):   GLPI_{$uuid}-{$itemtype}-{$items_id}/{$event}@{$uname}
        // - with related item (other events):      GLPI_{$uuid}-{$itemtype}-{$items_id}/{$event}.{$time}.{$rand}@{$uname}
        $new_pattern = '/'
            . 'GLPI'
            . '_(?<uuid>[a-z0-9]+)' // uuid
            . '(-(?<itemtype>[a-z\-]+)-(?<items_id>[0-9]+))?' // optional itemtype + items_id (only when related to an item)
            . '\/(?<event>[a-z_]+)' // event
            . '(\.[0-9]+\.[0-9]+)?' // optional time + rand (only when NOT related to an item OR when event is not the reference one)
            . '@.+'     // uname
            . '/i';
        $values = [];
        if (preg_match($new_pattern, $header, $values) === 1) {
            return [
                'uuid'     => $values['uuid'],
                'itemtype' => !empty($values['itemtype']) ? str_replace('-', '\\', $values['itemtype']) : null, // restore backslashes in namespaced classes
                'items_id' => !empty($values['items_id']) ? (int) $values['items_id'] : null,
                'event'    => $values['event'],
            ];
        }

        // Message-Id generated by GLPI >= 10.0.0 < 10.0.7
        // - without related item:  GLPI_{$uuid}.{$time}.{$rand}@{$uname}
        // - with related item:     GLPI_{$uuid}-{$itemtype}-{$items_id}.{$time}.{$rand}@{$uname}
        $old_pattern_1 = '/'
            . 'GLPI'
            . '_(?<uuid>[a-z0-9]+)' // uuid
            . '(-(?<itemtype>[a-z]+)-(?<items_id>[0-9]+))?' // optionnal itemtype + items_id
            . '\.[0-9]+' // time()
            . '\.[0-9]+' // rand()
            . '@.+'     // uname
            . '/i';
        $values = [];
        if (preg_match($old_pattern_1, $header, $values) === 1) {
            return [
                'uuid'     => $values['uuid'],
                'itemtype' => !empty($values['itemtype']) ? $values['itemtype'] : null,
                'items_id' => !empty($values['items_id']) ? (int) $values['items_id'] : null,
                'event'    => null,
            ];
        }

        // Message-Id generated by GLPI < 10.0.0
        // - for tickets:           GLPI-{$items_id}.{$time}.{$rand}@{$uname}
        // - without related item:  GLPI.{$time}.{$rand}@{$uname}
        // - with related item:     GLPI-{$itemtype}-{$items_id}.{$time}.{$rand}@{$uname}
        $old_pattern_2 = '/'
            . 'GLPI'
            . '(-(?<itemtype>[a-z]+))?' // optionnal itemtype
            . '(-(?<items_id>[0-9]+))?' // optionnal items_id
            . '\.[0-9]+' // time()
            . '\.[0-9]+' // rand()
            . '@.+' // uname
            . '/i';
        $values = [];
        if (preg_match($old_pattern_2, $header, $values) === 1) {
            return [
                'uuid'     => null,
                'itemtype' => !empty($values['itemtype']) ? $values['itemtype'] : (!empty($values['items_id']) ? Ticket::class : null),
                'items_id' => !empty($values['items_id']) ? (int) $values['items_id'] : null,
                'event'    => null,
            ];
        }

        return null;
    }

    /**
     * @param string $name
     * @param int $value  (default 0)
     * @param int $rand
     *
     * @return void
     **/
    public static function showMaxFilesize($name, $value = 0, $rand = null)
    {

        $sizes[0] = __('No import');
        for ($index = 1; $index < 100; $index++) {
            $sizes[$index * 1048576] = sprintf(__('%s Mio'), $index);
        }

        if ($rand === null) {
            $rand = mt_rand();
        }

        Dropdown::showFromArray($name, $sizes, ['value' => $value, 'rand' => $rand]);
    }


    public function cleanDBonPurge()
    {
        // mailcollector for RuleMailCollector, _mailgate for RuleTicket
        Rule::cleanForItemCriteria($this, 'mailcollector');
        Rule::cleanForItemCriteria($this, '_mailgate');
    }

    /**
     * Get the requester email address.
     *
     * @param IMessage $message
     *
     * @return string|null
     */
    private function getRequesterEmail(IMessage $message): ?string
    {
        $email = null;

        if ($this->fields['requester_field'] === self::REQUESTER_FIELD_REPLY_TO) {
            // Try to find requester in "reply-to"
            $email = $this->getEmailFromHeader($message, 'reply-to');
        }

        if ($email === null) {
            // Fallback on default "from"
            $email = $this->getEmailFromHeader($message, 'from');
        }

        return $email;
    }

    /**
     * Get the first email address from given header.
     *
     * @param IMessage $message
     * @param string   $header_name
     *
     * @return string|null
     */
    private function getEmailFromHeader(IMessage $message, string $header_name): ?string
    {
        return $this->getEmailsFromHeader($message, $header_name)[0] ?? null;
    }

    /**
     * Get the email addresses from given header.
     * Empty addresses (e.g. from an empty group like `undisclosed-recipients:;`) are ignored.
     *
     * @param IMessage $message
     * @param string   $header_name
     *
     * @return string[]
     */
    private function getEmailsFromHeader(IMessage $message, string $header_name): array
    {
        $header = $message->getHeader($header_name);
        if (!$header instanceof AddressHeader) {
            return [];
        }

        $emails = [];
        foreach ($header->getAddresses() as $address) {
            $email = trim($address->getEmail());
            if ($email !== '') {
                $emails[] = $email;
            }
        }

        return $emails;
    }

    /**
     * Get the decoded value of given header.
     *
     * @param IMessage $message
     * @param string   $header_name
     *
     * @return string|null
     */
    private function getHeaderValue(IMessage $message, string $header_name): ?string
    {
        $header = $message->getHeader($header_name);

        return $header !== null ? $this->decodeHeaderValue($header->getRawValue()) : null;
    }

    /**
     * Unfold and decode the given raw header value.
     *
     * @param string $value
     *
     * @return string
     */
    private function decodeHeaderValue(string $value): string
    {
        $value = trim(preg_replace('/\r?\n[ \t]+/', ' ', $value));

        try {
            return iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
        } catch (IconvException) {
            return $value;
        }
    }


    /**
     * Retrieve properly decoded content
     *
     * @param IMessagePart $part Message Part
     *
     * @return string
     */
    public function getDecodedContent(IMessagePart $part)
    {
        // Contents decoded from their transfer encoding, but not converted from their charset.
        $contents = $part->getBinaryContentStream()?->getContents() ?? '';

        if (
            !$part instanceof IMimePart
            || $part->getHeader('content-type') === null
            || preg_match('/^text\//', $part->getContentType()) !== 1
        ) {
            return $contents; // No charset conversion content type header is not set or content is not text/*
        }

        $charset = $part->getHeaderParameter('content-type', 'charset');

        // If charset is not specified, fallback on detected encoding
        if ($charset === null) {
            $charset = $this->detectCharset($contents);
        }

        if (strtoupper($charset) === 'UTF-8' && !mb_check_encoding($contents, 'UTF-8')) {
            // The sender declared the `UTF-8` charset, but did not honor it.
            // Invalid UTF-8 sequences would be rejected by the DB server, so contents encoding
            // has to be detected, to be able to convert them.
            // See https://github.com/glpi-project/glpi/issues/25325
            $charset = $this->detectCharset($contents);
        }

        if (strtoupper($charset) != 'UTF-8') {
            /* mbstring functions do not handle the 'ks_c_5601-1987' &
             * 'ks_c_5601-1989' charsets. However, these charsets are used, for
             * example, by various versions of Outlook to send Korean characters.
             * Use UHC (CP949) encoding instead. See, e.g.,
             * http://lists.w3.org/Archives/Public/ietf-charsets/2001AprJun/0030.html */
            if (in_array(strtolower($charset), ['ks_c_5601-1987', 'ks_c_5601-1989'])) {
                $charset = 'UHC';
            }

            if (in_array(strtoupper($charset), array_map('strtoupper', mb_list_encodings()))) {
                $contents = mb_convert_encoding($contents, 'UTF-8', $charset);
            } else {
                // Convert Windows charsets names
                if (preg_match('/^WINDOWS-\d{4}$/i', $charset)) {
                    $charset = preg_replace('/^WINDOWS-(\d{4})$/i', 'CP$1', $charset);
                }
                //convert ISO-8859-8-i
                if (strtoupper($charset) === 'ISO-8859-8-I') {
                    $charset = 'ISO-8859-8';
                }


                // Try to convert using iconv with TRANSLIT, then with IGNORE.
                // TRANSLIT may result in failure depending on system iconv implementation.
                $converted = null;
                foreach (['UTF-8//TRANSLIT', 'UTF-8//IGNORE'] as $target_charset) {
                    try {
                        $converted = @iconv($charset, $target_charset, $contents);
                        break;
                    } catch (IconvException) {
                        // Conversion failed, try the next target charset, or fallback below.
                    }
                }

                if ($converted === null) {
                    // The declared charset is not supported by iconv either. It may not even be a
                    // charset name at all (e.g. `Content-Type: text/html; charset="text/html"`).
                    // Fallback on detected encoding, as if no charset was declared.
                    $converted = mb_convert_encoding($contents, 'UTF-8', $this->detectCharset($contents));
                }

                $contents = $converted;
            }
        }

        return $contents;
    }

    /**
     * Detect the charset of the given contents.
     *
     * Used when the message part declares no charset, or declares one that cannot be used
     * for conversion.
     *
     * @param string $contents
     *
     * @return string
     */
    private function detectCharset(string $contents): string
    {
        return mb_check_encoding($contents, 'UTF-8') ? 'UTF-8' : 'ISO-8859-1';
    }


    public static function getIcon()
    {
        return "ti ti-inbox";
    }
}
