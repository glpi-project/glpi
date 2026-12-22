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

use Glpi\DBAL\QuerySubQuery;
use Glpi\Toolbox\Filesystem;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

use function Safe\getimagesize;
use function Safe\preg_match;
use function Safe\preg_match_all;
use function Safe\preg_replace;
use function Safe\strtotime;

class NotificationEventMailing extends NotificationEventAbstract
{
    /**
     * Mailer service.
     */
    private static ?GLPIMailer $mailer = null;

    public static function getTargetFieldName()
    {
        return 'email';
    }


    public static function getTargetField(&$data)
    {
        $field = self::getTargetFieldName();

        if (
            !isset($data[$field])
            && isset($data['users_id'])
        ) {
            // No email set : get default for user
            $data[$field] = UserEmail::getDefaultForUser($data['users_id']);
        }

        if (empty($data[$field]) || !NotificationMailing::isUserAddressValid($data[$field])) {
            $data[$field] = null;
        } else {
            $data[$field] = trim(Toolbox::strtolower($data[$field]));
        }

        return $field;
    }


    public static function canCron()
    {
        return true;
    }


    public static function getAdminData()
    {
        global $CFG_GLPI;

        $admin = Config::getAdminEmailSender();
        if ($admin['email'] !== null) {
            $admin['language'] = $CFG_GLPI['language'];

            $user = new User();
            if ($user->getFromDBbyEmail($admin['email'])) {
                $admin['users_id'] = $user->getID();
            }

            return $admin;
        }

        return [];
    }


    public static function getEntityAdminsData($entity)
    {
        global $CFG_GLPI;

        $admin = Config::getAdminEmailSender($entity);
        if ($admin['email'] !== null) {
            $admin['language'] = $CFG_GLPI['language'];

            $user = new User();
            if ($user->getFromDBbyEmail($admin['email'])) {
                $admin['users_id'] = $user->getID();
            }

            return [$admin];
        }

        return [];
    }

    public static function send(array $data)
    {
        global $CFG_GLPI, $DB;

        $processed = [];

        // Init transport once to avoid login in to the smtp server for every mail
        $transport = Transport::fromDsn(GLPIMailer::buildDsn(true));

        foreach ($data as $row) {
            if ((bool) $row['is_body_encrypted']) {
                $glpi_key = new GLPIKey();
                $row['body_text'] = $glpi_key->decrypt($row['body_text']);
                $row['body_html'] = $glpi_key->decrypt($row['body_html']);
            }

            //make sure mailer is reset on each mail
            $mmail = self::$mailer ?? new GLPIMailer($transport);
            $mail = $mmail->getEmail();
            $current = new QueuedNotification();
            $current->getFromResultSet($row);

            try {
                $headers = importArrayFromDB($current->fields['headers']);
                if (count($headers)) {
                    foreach ($headers as $key => $val) {
                        $mail->getHeaders()->addTextHeader($key, $val);
                    }
                }

                if ($current->fields['event'] === null) {
                    // Notifications that were pushed in queue before upgrade to GLPI 10.0.8+ have a `null` value in `event` field.
                    // Build the `In-Reply-To` header as it was done before GLPI 10.0.8.
                    $mail->getHeaders()->addTextHeader(
                        'In-Reply-To',
                        str_replace(
                            [
                                '%uuid',
                                '%itemtype',
                                '%items_id',
                            ],
                            [
                                Config::getUuid('notification'),
                                $current->fields['itemtype'],
                                $current->fields['items_id'],
                            ],
                            '<GLPI-%uuid-%itemtype-%items_id>'
                        )
                    );
                } elseif (is_a($current->fields['itemtype'], CommonDBTM::class, true)) {
                    $reference_event = $current->fields['itemtype']::getMessageReferenceEvent($current->fields['event']);
                    if ($reference_event !== null && $reference_event !== $current->fields['event']) {
                        // Add `In-Reply-To` and `References` for mail grouping in reader when:
                        // - there is a reference event (i.e. we want to add current notification to a thread)
                        // - event is not the reference event (i.e. the thread has already be initiated).
                        // see https://datatracker.ietf.org/doc/html/rfc2822#section-3.6.4
                        $email_ref = NotificationTarget::getMessageIdForEvent(
                            $current->fields['itemtype'],
                            $current->fields['items_id'],
                            $reference_event
                        );
                        $mail->getHeaders()->addTextHeader('In-Reply-To', "<{$email_ref}>");
                        $mail->getHeaders()->addTextHeader("References", "<{$email_ref}>");
                    }
                }

                $mail->from(new Address($current->fields['sender'], $current->fields['sendername']));

                if ($current->fields['replyto']) {
                    $mail->replyTo(new Address($current->fields['replyto'], $current->fields['replytoname']));
                }
                $mail->subject($current->fields['name']);

                $is_html = !empty($current->fields['body_html']);

                $documents_ids = [];
                $documents_to_attach = [];

                $user = new User();
                $is_anonymous_requester = !$user->getFromDBbyEmail($current->fields['recipient']);

                if ($is_html || $current->fields['attach_documents'] !== NotificationSetting::ATTACH_NO_DOCUMENT) {
                    if ($current->fields['attach_documents'] === NotificationSetting::ATTACH_FROM_TRIGGER_ONLY) {
                        $itemtype_for_docs = $current->fields['itemtype_trigger'];
                        $items_id_for_docs = $current->fields['items_id_trigger'];
                    } else {
                        $itemtype_for_docs = $current->fields['itemtype'];
                        $items_id_for_docs = $current->fields['items_id'];
                    }

                    // Retieve document list if mail is in HTML format (for inline images)
                    // or if documents are attached to mail.
                    $item_for_docs = getItemForItemtype($itemtype_for_docs);
                    if (
                        $item_for_docs !== false
                        && (
                            $items_id_for_docs > 0
                            || ($itemtype_for_docs == Entity::class && $items_id_for_docs == 0)
                        )
                        && $item_for_docs->getFromDB($items_id_for_docs)
                    ) {
                        $doc_crit = [
                            'items_id' => $items_id_for_docs,
                            'itemtype' => $itemtype_for_docs,
                        ];

                        if (is_a($current->fields['itemtype'], CommonITILObject::class, true)) {
                            // Attach documents from child, unless only documents from trigger should be attached
                            if (
                                $item_for_docs instanceof CommonITILObject
                                && $current->fields['attach_documents'] !== NotificationSetting::ATTACH_FROM_TRIGGER_ONLY
                            ) {
                                $user = new User();
                                $user->getFromDBbyEmail($current->fields['recipient']);
                                $doc_crit = $item_for_docs->getAssociatedDocumentsCriteria(false, $is_anonymous_requester ? null : $user, $is_anonymous_requester);
                            }

                            if ($is_html) {
                                // Remove documents having "NO_TIMELINE" position if mail is HTML, as
                                // these documents corresponds to inlined images.
                                // If notification is in plain text, they should be kepts as they cannot be rendered in text.
                                $doc_crit[] = [
                                    'timeline_position'  => ['>', CommonITILObject::NO_TIMELINE],
                                ];
                            }
                        }
                        $doc_items_iterator = $DB->request(
                            [
                                'SELECT' => ['documents_id'],
                                'FROM'   => Document_Item::getTable(),
                                'WHERE'  => [
                                    $doc_crit,
                                    ...Document_Item::getPrivacyRestrictionCriteria($user, $current->fields['entities_id']),
                                ],
                            ]
                        );
                        foreach ($doc_items_iterator as $doc_item) {
                            $documents_ids[] = $doc_item['documents_id'];
                        }
                    }
                }

                if (!$is_html) {
                    $mail->text($current->fields['body_text']);
                    if (
                        $current->fields['attach_documents'] !== NotificationSetting::ATTACH_NO_DOCUMENT
                        && (!$is_anonymous_requester || $CFG_GLPI['attach_documents_to_notifications_for_anonymous'])
                    ) {
                        // Attach all documents
                        $documents_to_attach = $documents_ids;
                    }
                } else {
                    $inline_docs = [];
                    foreach ($documents_ids as $document_id) {
                        $doc = new Document();
                        if ($doc->getFromDB($document_id) === false) {
                            trigger_error(sprintf('Unable to load document %d.', $document_id), E_USER_WARNING);
                            continue;
                        }
                        // Add embedded image if tag present in ticket content
                        if (
                            preg_match_all(
                                '/' . preg_quote($doc->fields['tag']) . '/',
                                $current->fields['body_html'],
                                $matches,
                                PREG_PATTERN_ORDER
                            )
                        ) {
                            $image_path = $doc->fields['filepath'] !== null
                                ? Filesystem::getPathIfInsideDirectory($doc->fields['filepath'], GLPI_DOC_DIR)
                                : null;

                            // Make sure file still exists
                            if ($image_path === null) {
                                trigger_error('Failed to add document ' . $doc->fields['filepath'] . ' to mail: file not found', E_USER_WARNING);
                                continue;
                            }

                            // Prefix with document ID, as several documents may share the same filename
                            $cid = $document_id . '-' . $doc->fields['filename'];
                            $mail->embedFromPath($image_path, $cid);
                            $inline_docs[$document_id] = $cid;
                        } else {
                            if (
                                $current->fields['attach_documents'] !== NotificationSetting::ATTACH_NO_DOCUMENT
                                && (!$is_anonymous_requester || $CFG_GLPI['attach_documents_to_notifications_for_anonymous'])
                            ) {
                                // Attach only documents that are not inlined images
                                $documents_to_attach[] = $document_id;
                            }
                        }
                    }

                    // manage inline images (and not added as documents in object)
                    // The str_contains() check avoids running the regex on the
                    // whole body when there is no inline document reference.
                    $matches = [];
                    if (
                        str_contains($current->fields['body_html'], 'document.send.php')
                        && preg_match_all(
                            "/<img[^>]*src=(\"|')[^\"']*document\.send\.php\?docid(?:=|&#61;)([0-9]+)[^\"']*(\"|')[^<]*>/",
                            $current->fields['body_html'],
                            $matches
                        )
                    ) {
                        $embeddable_docs_ids = self::getEmbeddableDocumentsIds(
                            $current->fields,
                            $user,
                            $is_anonymous_requester
                        );
                        foreach ($matches[2] as $pos => $docID) {
                            if (isset($inline_docs[$docID])) {
                                // Already in mapping
                                continue;
                            }

                            if (!in_array((int) $docID, $embeddable_docs_ids, true)) {
                                // The body may contain user-controlled content: never embed a document
                                // that is not related to the notification.
                                continue;
                            }

                            $doc = new Document();
                            if ($doc->getFromDB($docID) === false) {
                                $inline_docs[$docID] = 'notfound'; // Add mapping entry to ensure that src is converted to an absolute URL
                                trigger_error(sprintf('Unable to load document %d.', $docID), E_USER_WARNING);
                                continue;
                            }

                            $image_path = $doc->fields['filepath'] !== null
                                ? Filesystem::getPathIfInsideDirectory($doc->fields['filepath'], GLPI_DOC_DIR)
                                : null;

                            // Make sure file still exists
                            if ($image_path === null) {
                                trigger_error('Failed to add document ' . $doc->fields['filepath'] . ' to mail: file not found', E_USER_WARNING);
                                continue;
                            }

                            //find width
                            $custom_width = null;
                            if (preg_match("/width=[\"|'](\d+)(\.\d+)?[\"|']/", $matches[0][$pos], $wmatches)) {
                                $custom_width = intval($wmatches[1]);
                            }
                            $custom_height = null;
                            if (preg_match("/height=[\"|'](\d+)(\.\d+)?[\"|']/", $matches[0][$pos], $hmatches)) {
                                $custom_height = intval($hmatches[1]);
                            }

                            if ($custom_width !== null && $custom_width <= 0) {
                                $custom_width = null;
                            }
                            if ($custom_height !== null && $custom_height <= 0) {
                                $custom_height = null;
                            }

                            if ($custom_height !== null || $custom_width !== null) {
                                if ($custom_width === null || $custom_height === null) {
                                    // When either width or height is null, but the other is defined,
                                    // compute the missing dimension using a cross-multiplication.
                                    $img_infos = getimagesize($image_path);

                                    if (!$img_infos) {
                                        // Failure to read image size, skip to avoid a divide by zero exception
                                        continue;
                                    }

                                    $initial_width = $img_infos[0];
                                    $initial_height = $img_infos[1];

                                    if ($custom_height === null) {
                                        $custom_height = max(
                                            1,
                                            (int) round($initial_height * $custom_width / $initial_width)
                                        );
                                    } else {
                                        $custom_width = max(
                                            1,
                                            (int) round($initial_width * $custom_height / $initial_height)
                                        );
                                    }
                                }

                                if ($custom_width > 0 && $custom_height > 0) {
                                    $image_path = Document::getResizedImagePath(
                                        $image_path,
                                        $custom_width,
                                        $custom_height
                                    );
                                }
                            }

                            $cid = $docID . '-' . $doc->fields['filename'];
                            $mail->embedFromPath($image_path, $cid);
                            $inline_docs[$docID] = $cid;
                        }
                    }

                    // replace img[src] by cid:tag in html content
                    // replace a[href] by absolute URL
                    foreach ($inline_docs as $docID => $cid) {
                        $current->fields['body_html'] = preg_replace(
                            [
                                '/src=["\'][^"\']*document\.send\.php\?docid(?:=|&#61;)' . $docID . '(&[^"\']+)?["\']/',
                                '/href=["\'][^"\']*document\.send\.php\?docid(?:=|&#61;)' . $docID . '(&[^"\']+)?["\']/',
                            ],
                            [
                                // 'cid' must be identical as second arg used in `embedFromPath` method
                                // Symfony/Mime will then replace it by an auto-generated value
                                // see Symfony\Mime\Email::prepareParts()
                                'src="cid:' . $cid . '" style="max-width: 100%; height: auto;"',
                                'href="' . htmlescape($CFG_GLPI['url_base'] . '/front/document.send.php?docid=' . $docID) . '$1"',
                            ],
                            $current->fields['body_html']
                        );
                    }

                    $mail->text($current->fields['body_text']);
                    $mail->html($current->fields['body_html']);
                }

                self::attachDocuments($mail, $documents_to_attach);

                $recipient = $current->fields['recipient'];
                if (defined('GLPI_FORCE_MAIL')) {
                    Toolbox::deprecated('Usage of the `GLPI_FORCE_MAIL` constant is deprecated. Please use a mail catcher service instead.');
                    //force recipient to configured email address
                    $recipient = GLPI_FORCE_MAIL;
                    //add original email address to message body
                    $text = sprintf(__('Original email address was %1$s'), $current->fields['recipient']);
                    $mail->text($mail->getTextBody() . "\n" . $text);
                    if ($is_html) {
                        $mail->html($mail->getHtmlBody() . "<br/>" . htmlescape($text));
                    }
                }

                $mail->to(new Address($recipient, $current->fields['recipientname']));

                if (!empty($current->fields['messageid'])) {
                    $mail->getHeaders()->addHeader('Message-Id', $current->fields['messageid']);
                }
            } catch (Throwable $e) {
                self::handleFailedSend($current, $e->getMessage());
                continue;
            }

            if (!$mmail->send()) {
                self::handleFailedSend($current, $mmail->getError());
            } else {
                //TRANS to be written in logs %1$s is the to email / %2$s is the subject of the mail
                Toolbox::logInFile(
                    "mail",
                    sprintf(
                        __('%1$s: %2$s'),
                        sprintf(
                            __('An email was sent to %s'),
                            $current->fields['recipient']
                        ),
                        $current->fields['name'] . "\n"
                    )
                );
                $processed[] = $current->getID();
                $current->update(['id'        => $current->fields['id'],
                    'sent_time' => $_SESSION['glpi_currenttime'],
                ]);
                $current->delete(['id'        => $current->fields['id']]);
            }
        }

        return count($processed);
    }

    /**
     * Handle a failure when trying to send an email
     *
     * - write an entry in log file "mail-error"
     * - update the number of retries in notification or delete it when number of retries is reached
     *
     * @param QueuedNotification $notification The notification that failed
     * @param string $error The error message to log
     * @return void
     */
    private static function handleFailedSend(QueuedNotification $notification, string $error): void
    {
        global $CFG_GLPI;

        $messageerror = __s('Error in sending the email');
        Session::addMessageAfterRedirect($messageerror . "<br/>" . htmlescape($error), true, ERROR);

        $retries = $CFG_GLPI['smtp_max_retries'] - $notification->fields['sent_try'];
        Toolbox::logInFile(
            "mail-error",
            sprintf(
                __('%1$s. Message: %2$s, Error: %3$s') . "\n",
                sprintf(
                    __('Warning: an email was undeliverable to %s with %d retries remaining'),
                    $notification->fields['recipient'],
                    $retries
                ),
                $notification->fields['name'],
                $error
            )
        );

        if ($retries <= 0) {
            Toolbox::logInFile(
                "mail-error",
                sprintf(
                    __('%1$s: %2$s'),
                    sprintf(
                        __('Fatal error: giving up delivery of email to %s'),
                        $notification->fields['recipient']
                    ),
                    $notification->fields['name'] . "\n"
                )
            );
            $notification->delete(['id' => $notification->fields['id']]);
        }

        $input = [
            'id'        => $notification->fields['id'],
            'sent_try'  => $notification->fields['sent_try'] + 1,
        ];

        if ($CFG_GLPI["smtp_retry_time"] > 0) {
            $input['send_time'] = date("Y-m-d H:i:s", strtotime('+' . $CFG_GLPI["smtp_retry_time"] . ' minutes')); //Delay X minutes to try again
        }
        $notification->update($input);
    }

    /**
     * Attach documents to message.
     * Documents will not be attached if configuration says they should not be.
     *
     * @param Email $mail
     * @param array $documents_ids
     *
     * @return void
     */
    private static function attachDocuments(Email $mail, array $documents_ids): void
    {
        $document = new Document();
        foreach ($documents_ids as $document_id) {
            if ($document->getFromDB($document_id) === false) {
                trigger_error(sprintf('Unable to load document %d.', $document_id), E_USER_WARNING);
                continue;
            }
            $path = $document->fields['filepath'] !== null
                ? Filesystem::getPathIfInsideDirectory($document->fields['filepath'], GLPI_DOC_DIR)
                : null;

            if ($path !== null) {
                $mail->attachFromPath($path, $document->fields['filename']);
            }
        }
    }

    /**
     * IDs of the documents that the HTML body of a queued notification may embed:
     * those linked to the notified item (and to its visible children for ITIL objects),
     * to the trigger item, or to the notification template; private links are kept only
     * when the recipient may see them.
     *
     * @param array<string, mixed> $notification Queued notification fields
     * @param User                 $recipient    Recipient, an empty `User` when anonymous
     *
     * @return int[]
     */
    private static function getEmbeddableDocumentsIds(array $notification, User $recipient, bool $is_anonymous_recipient): array
    {
        global $DB;

        $criteria = [
            [
                'itemtype' => NotificationTemplateTranslation::class,
                'items_id' => new QuerySubQuery([
                    'SELECT' => 'id',
                    'FROM'   => NotificationTemplateTranslation::getTable(),
                    'WHERE'  => ['notificationtemplates_id' => $notification['notificationtemplates_id']],
                ]),
            ],
        ];
        $items = [
            [$notification['itemtype'] ?? null, $notification['items_id'] ?? null],
            [$notification['itemtype_trigger'] ?? null, $notification['items_id_trigger'] ?? null],
        ];
        foreach (array_unique($items, SORT_REGULAR) as [$itemtype, $items_id]) {
            if (!is_string($itemtype) || $itemtype === '') {
                continue;
            }
            $item = getItemForItemtype($itemtype);
            if ($item instanceof CommonITILObject && $item->getFromDB($items_id)) {
                $criteria[] = $item->getAssociatedDocumentsCriteria(
                    false,
                    $is_anonymous_recipient ? null : $recipient,
                    $is_anonymous_recipient
                );
            } else {
                $criteria[] = ['itemtype' => $itemtype, 'items_id' => $items_id];
            }
        }

        $iterator = $DB->request([
            'SELECT' => 'documents_id',
            'FROM'   => Document_Item::getTable(),
            'WHERE'  => [
                'OR' => $criteria,
                ...Document_Item::getPrivacyRestrictionCriteria($recipient, $notification['entities_id']),
            ],
        ]);

        return array_map('intval', array_column(iterator_to_array($iterator, false), 'documents_id'));
    }

    #[Override]
    protected static function extraRaise($params)
    {
        //Set notification's signature (the one which corresponds to the entity)
        $entity = $params['notificationtarget']->getEntity();
        $params['template']->setSignature(Notification::getMailingSignature($entity));
    }

    public static function setMailer(?GLPIMailer $mailer): void
    {
        self::$mailer = $mailer;
    }
}
