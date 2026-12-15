/**
 * ---------------------------------------------------------------------
 *
 * GLPI - Gestionnaire Libre de Parc Informatique
 *
 * http://glpi-project.org
 *
 * @copyright 2015-2026 Teclib' and contributors.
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

/* global glpi_toast_error, glpi_confirm_danger */

import { post } from "/js/modules/Ajax.js";

const content_selector  = "[data-glpi-add-comments-content]";
const submit_selector   = "[data-glpi-add-comments-submit]";
const kb_id_selector    = "[data-glpi-kb-id]";
const comments_selector = "[data-glpi-comments]";
const comment_edit_selector = "[data-glpi-comment-edit]";
const comment_delete_selector = "[data-glpi-comment-delete]";
const comment_content_selector = "[data-glpi-comment-content]";
const comment_edit_form_selector = "[data-glpi-comment-edit-form]";
const comment_edit_textarea_selector = "[data-glpi-comment-edit-textarea]";
const comment_edit_cancel_selector = "[data-glpi-comment-edit-cancel]";
const comment_edit_submit_selector = "[data-glpi-comment-edit-submit]";
const comments_empty_selector = "[data-glpi-comments-empty]";
const reply_trigger_selector = "[data-glpi-reply-trigger]";
const reply_btn_selector = "[data-glpi-reply-btn]";
const reply_form_selector = "[data-glpi-reply-form]";
const reply_textarea_selector = "[data-glpi-reply-textarea]";
const reply_cancel_selector = "[data-glpi-reply-cancel]";
const reply_submit_selector = "[data-glpi-reply-submit]";
const comment_thread_selector = "[data-glpi-comment-thread]";
const pending_anchor_preview_selector = "[data-glpi-pending-anchor-preview]";
const pending_anchor_quote_selector   = "[data-glpi-pending-anchor-quote]";
const pending_anchor_cancel_selector  = "[data-glpi-pending-anchor-cancel]";
const comments_focus_class = "kb-comments--has-focus";
const thread_focus_class   = "kb-comment-thread--focused";

export class GlpiKnowbaseCommentsPanelController
{
    /**
     * @type {HTMLElement}
     */
    #container;

    /**
     * @type {{prefix: string, exact: string, suffix: string, occurrence: number}|null}
     */
    #pending_anchor = null;

    /**
     * @type {string|null}
     */
    #focused_thread_id = null;

    constructor(container)
    {
        this.#container = container;
        this.#initEventListeners();

        this.#container.addEventListener('glpi:kb:set-pending-comment-anchor', (e) => {
            this.#setPendingAnchor(e.detail.anchor);
        });

        this.#container.addEventListener('glpi:kb:focus-pending-comment-composer', (e) => {
            if (this.#pending_anchor === e.detail.anchor) {
                this.#getContentTextarea().focus();
            }
        });

        this.#container.addEventListener('glpi:kb:focus-comment', (e) => {
            this.#focusThread(e.detail.id, e.detail.source);
        });

        // The panel DOM is replaced on reload, so the state goes with it.
        this.#container.addEventListener('glpi:kb:panel-loaded', () => {
            this.#clearPendingAnchor();
            this.#focusThread(null, 'panel');
        });
    }

    #initEventListeners()
    {
        this.#container.addEventListener('click', (e) => {
            this.#focusFromEventTarget(e.target);

            // Submit new comment
            const submit = e.target.closest(submit_selector);
            if (submit) {
                this.#submitComment();
            }

            // Edit comment button
            const edit_btn = e.target.closest(comment_edit_selector);
            if (edit_btn) {
                this.#showEditForm(edit_btn);
            }

            // Cancel edit button
            const cancel_btn = e.target.closest(comment_edit_cancel_selector);
            if (cancel_btn) {
                this.#hideEditForm(cancel_btn);
            }

            // Submit edit button
            const submit_edit_btn = e.target.closest(comment_edit_submit_selector);
            if (submit_edit_btn) {
                this.#submitEditComment(submit_edit_btn);
            }

            // Delete comment button
            const delete_btn = e.target.closest(comment_delete_selector);
            if (delete_btn) {
                this.#deleteComment(delete_btn);
            }

            // Reply button
            const reply_btn = e.target.closest(reply_btn_selector);
            if (reply_btn) {
                this.#showReplyForm(reply_btn);
            }

            // Cancel reply button
            const reply_cancel_btn = e.target.closest(reply_cancel_selector);
            if (reply_cancel_btn) {
                this.#hideReplyForm(reply_cancel_btn);
            }

            // Submit reply button
            const reply_submit_btn = e.target.closest(reply_submit_selector);
            if (reply_submit_btn) {
                this.#submitReply(reply_submit_btn);
            }

            // Cancel commenting on the current selection
            const pending_cancel_btn = e.target.closest(pending_anchor_cancel_selector);
            if (pending_cancel_btn) {
                this.#clearPendingAnchor();
            }
        });

        // Show/hide reply trigger on thread hover
        this.#container.addEventListener('mouseenter', (e) => {
            const thread = e.target.closest(comment_thread_selector);
            if (thread) {
                const trigger = thread.querySelector(reply_trigger_selector);
                if (trigger) {
                    trigger.classList.remove('opacity-0-hoverable');
                    trigger.classList.add('opacity-100-hoverable');
                }
            }
        }, true);

        this.#container.addEventListener('mouseleave', (e) => {
            const thread = e.target.closest(comment_thread_selector);
            if (thread) {
                const trigger = thread.querySelector(reply_trigger_selector);
                if (trigger) {
                    trigger.classList.add('opacity-0-hoverable');
                    trigger.classList.remove('opacity-100-hoverable');
                }
            }
        }, true);

        // Keyboard parity: role="button" on the card would wrap nested buttons.
        this.#container.addEventListener('focusin', (e) => {
            this.#focusFromEventTarget(e.target);
        });

        // On `document`: clicking a card leaves the DOM focus on <body>.
        document.addEventListener('keydown', (e) => {
            if (e.key === 'Escape' && this.#focused_thread_id !== null) {
                this.#focusThread(null, 'panel');
            }
        });
    }

    #showEditForm(edit_btn)
    {
        const comment_card = edit_btn.closest('[data-testid="comment"]');
        const content = comment_card.querySelector(comment_content_selector);
        const form = comment_card.querySelector(comment_edit_form_selector);

        content.classList.add('d-none');
        form.classList.remove('d-none');

        const textarea = form.querySelector(comment_edit_textarea_selector);
        textarea.focus();
    }

    #hideEditForm(cancel_btn)
    {
        const comment_card = cancel_btn.closest('[data-testid="comment"]');
        const content = comment_card.querySelector(comment_content_selector);
        const form = comment_card.querySelector(comment_edit_form_selector);

        form.classList.add('d-none');
        content.classList.remove('d-none');
    }

    async #submitEditComment(submit_btn)
    {
        const comment_card = submit_btn.closest('[data-testid="comment"]');
        const comment_id   = comment_card.dataset.glpiCommentId;
        const form         = comment_card.querySelector(comment_edit_form_selector);
        const textarea     = form.querySelector(comment_edit_textarea_selector);
        const content      = comment_card.querySelector(comment_content_selector);

        this.#setButtonLoading(submit_btn, true);

        let result;
        try {
            const response = await post(`Knowbase/UpdateComment/${comment_id}`, {
                'content': textarea.value,
            });
            result = await response.json();
        } finally {
            this.#setButtonLoading(submit_btn, false);
        }

        // Update content and hide form
        this.#renderCommentContent(content, result.comment);
        form.classList.add('d-none');
        content.classList.remove('d-none');
    }

    /**
     * Reset this in a `finally`: a failed request must not leave a stuck spinner.
     *
     * @param {HTMLElement} button
     * @param {boolean} is_loading
     */
    #setButtonLoading(button, is_loading)
    {
        button.classList.toggle('pointer-events-none', is_loading);
        button.querySelector('[data-glpi-loading]').classList.toggle('d-none', !is_loading);
        button.querySelector('[data-glpi-icon]').classList.toggle('d-none', is_loading);
    }

    /**
     * Mirrors the server-side `{{ comment|nl2br }}` rendering (comment.html.twig)
     * using DOM APIs, so edited content can never be interpreted as HTML.
     *
     * @param {HTMLElement} content
     * @param {string} text
     */
    #renderCommentContent(content, text)
    {
        content.replaceChildren();
        const lines = text.split('\n');
        lines.forEach((line, index) => {
            content.append(document.createTextNode(line));
            if (index < lines.length - 1) {
                content.append(document.createElement('br'));
            }
        });
    }

    async #deleteComment(delete_btn)
    {
        const comment_card = delete_btn.closest('[data-testid="comment"]');
        const comment_id   = comment_card.dataset.glpiCommentId;

        // Ask for confirmation
        const confirmed = await glpi_confirm_danger({
            title: __('Delete comment'),
            message: __('Are you sure you want to delete this comment?'),
            confirm_label: __('Delete'),
        });
        if (!confirmed) {
            return;
        }

        // Delete comment on the backend
        await post(`Knowbase/PurgeComment/${comment_id}`);

        // Get the others comments from this thread
        const parent_thread = comment_card.closest('[data-glpi-comment-thread]');
        const comments = parent_thread.querySelectorAll('[data-glpi-comment-id]');

        if (comments.length === 1) {
            // This is the only comment in this thread, delete the whole thread
            const anchor_id = parent_thread.dataset.glpiCommentAnchor
                ? parent_thread.dataset.glpiCommentThread
                : null;

            // Otherwise the focus outlives its thread and the panel stays receded.
            if (parent_thread.dataset.glpiCommentThread === this.#focused_thread_id) {
                this.#focusThread(null, 'panel');
            }
            parent_thread.remove();

            if (anchor_id !== null) {
                // Dispatched on `document` for the same reason as glpi:kb:comment-anchored.
                document.dispatchEvent(new CustomEvent('glpi:kb:comment-unanchored', {
                    detail: { id: anchor_id },
                }));
            }
        } else {
            // Delete the comment
            comment_card.remove();
        }

        this.#updateCounter(-1);
        this.#showEmptyStateIfNoComments();
    }

    async #submitComment()
    {
        if (!this.#getContentTextarea().reportValidity()) {
            return;
        }

        this.#setButtonLoading(this.#getSubmitButton(), true);

        const pending_anchor = this.#pending_anchor;
        const body = { 'content': this.#getContentTextarea().value };
        if (pending_anchor) {
            body.anchor_prefix     = pending_anchor.prefix;
            body.anchor_exact      = pending_anchor.exact;
            body.anchor_suffix     = pending_anchor.suffix;
            body.anchor_occurrence = pending_anchor.occurrence;
        }

        let response;
        try {
            response = await post(`Knowbase/${this.#getKbId()}/AddComment`, body);
        } finally {
            // Always clear the pending anchor, even if the POST fails, so a
            // stale anchor can never leak into a later, unrelated submission.
            this.#clearPendingAnchor();
            this.#setButtonLoading(this.#getSubmitButton(), false);
        }

        this.#getContentTextarea().value = "";

        // Insert new comment
        const html = await response.text();
        this.#getCommentsDiv().insertAdjacentHTML('beforeend', html);
        this.#updateCounter(1);
        this.#hideEmptyState();
        this.#getCommentsDiv().lastElementChild.scrollIntoView();

        if (pending_anchor) {
            const inserted = this.#getCommentsDiv().lastElementChild;
            const raw = inserted?.dataset.glpiCommentAnchor;
            if (raw) {
                // Dispatched on `document`, not the container: the offcanvas panel
                // sits outside the article container, so bubbling wouldn't reach it.
                document.dispatchEvent(new CustomEvent('glpi:kb:comment-anchored', {
                    detail: { anchor: JSON.parse(raw) },
                }));
            }
        }
    }

    #getContentTextarea()
    {
        return this.#container.querySelector(content_selector);
    }

    /**
     * @param {{prefix: string, exact: string, suffix: string, occurrence: number}} anchor
     */
    #setPendingAnchor(anchor)
    {
        this.#pending_anchor = anchor;

        const preview = this.#container.querySelector(pending_anchor_preview_selector);
        const quote   = this.#container.querySelector(pending_anchor_quote_selector);
        if (preview && quote) {
            quote.textContent = anchor.exact;
            preview.classList.remove('d-none');
        }
    }

    #clearPendingAnchor()
    {
        this.#pending_anchor = null;

        const preview = this.#container.querySelector(pending_anchor_preview_selector);
        if (preview) {
            preview.classList.add('d-none');
        }
    }

    /**
     * @param {number|string|null} comment_id Root comment id, null to clear.
     * @param {'panel'|'article'} source Origin; only the far side scrolls.
     */
    #focusThread(comment_id, source)
    {
        const id = comment_id === null ? null : String(comment_id);
        if (id === this.#focused_thread_id) {
            return;
        }
        this.#focused_thread_id = id;

        const comments_div = this.#getCommentsDiv();
        if (!comments_div) {
            return;
        }

        comments_div.querySelectorAll(comment_thread_selector).forEach((thread) => {
            thread.classList.toggle(
                thread_focus_class,
                id !== null && thread.dataset.glpiCommentThread === id
            );
        });
        comments_div.classList.toggle(comments_focus_class, id !== null);

        if (id !== null && source === 'article') {
            comments_div
                .querySelector(`[data-glpi-comment-thread="${CSS.escape(id)}"]`)
                ?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }

        // Dispatched on `document` for the same reason as glpi:kb:comment-anchored.
        document.dispatchEvent(new CustomEvent('glpi:kb:comment-focus-changed', {
            detail: { id, source },
        }));
    }

    /**
     * @param {EventTarget} target
     */
    #focusFromEventTarget(target)
    {
        const comments_div = this.#getCommentsDiv();
        if (!comments_div || !comments_div.contains(target)) {
            return;
        }

        const thread = target.closest(comment_thread_selector);
        this.#focusThread(thread ? thread.dataset.glpiCommentThread : null, 'panel');
    }

    #getSubmitButton()
    {
        return this.#container.querySelector(submit_selector);
    }

    #getKbId()
    {
        return this.#container.querySelector(kb_id_selector).value;
    }

    #getCommentsDiv()
    {
        return this.#container.querySelector(comments_selector);
    }

    #updateCounter(delta)
    {
        // Dropdown badge
        const counter = document.querySelector('[data-glpi-kb-action-counter="comments"]');
        if (counter) {
            const current = parseInt(counter.textContent, 10) || 0;
            counter.textContent = Math.max(0, current + delta);
        }

        // Header count button
        const header_btn = document.querySelector('[data-glpi-comments-counter]');
        const current = parseInt(header_btn.textContent, 10) || 0;
        const updated = Math.max(0, current + delta);
        if (updated > 0) {
            header_btn.closest('[data-glpi-comments-counter-container]').classList.remove('d-none');
        }
        header_btn.textContent = _n('%s comment', '%s comments', updated).replace('%s', updated);
    }

    #getEmptyState()
    {
        return this.#container.querySelector(comments_empty_selector);
    }

    #hideEmptyState()
    {
        const empty = this.#getEmptyState();
        empty.classList.add('d-none');
    }

    #showEmptyStateIfNoComments()
    {
        const empty = this.#getEmptyState();
        const comments = this.#getCommentsDiv();
        const has_comments = comments.querySelectorAll('[data-testid="comment"]').length > 0;
        empty.classList.toggle('d-none', has_comments);
    }

    #showReplyForm(reply_btn)
    {
        const thread = reply_btn.closest(comment_thread_selector);
        const form = thread.querySelector(reply_form_selector);
        const trigger = thread.querySelector(reply_trigger_selector);

        trigger.classList.add('d-none');
        form.classList.remove('d-none');
        form.querySelector(reply_textarea_selector).focus();

        // Add a special class so we can merge the borders with the reply form.
        thread.classList.add('reply-shown');
    }

    #hideReplyForm(cancel_btn)
    {
        const thread = cancel_btn.closest(comment_thread_selector);
        const form = thread.querySelector(reply_form_selector);
        const trigger = thread.querySelector(reply_trigger_selector);

        form.classList.add('d-none');
        form.querySelector(reply_textarea_selector).value = '';
        trigger.classList.remove('d-none');

        // Remove the special temporary class to deal with borders
        thread.classList.remove('reply-shown');
    }

    async #submitReply(submit_btn)
    {
        const thread            = submit_btn.closest(comment_thread_selector);
        const form              = thread.querySelector(reply_form_selector);
        const textarea          = form.querySelector(reply_textarea_selector);
        const parent_comment_id = form.dataset.parentCommentId;

        const content = textarea.value.trim();
        if (!content) {
            return;
        }

        this.#setButtonLoading(submit_btn, true);

        let response;
        try {
            response = await post(`Knowbase/${this.#getKbId()}/AddComment`, {
                content : content,
                parent_comment_id : parent_comment_id,
            });
        } finally {
            this.#setButtonLoading(submit_btn, false);
        }

        // Insert new comment before the reply button
        const trigger = thread.querySelector(reply_trigger_selector);
        const html = await response.text();
        trigger.insertAdjacentHTML('beforebegin', html);
        this.#updateCounter(1);

        // Hide reply form and clear textarea
        textarea.value = '';
        form.classList.add('d-none');
        thread.querySelector(reply_trigger_selector).classList.remove('d-none');

        // Remove the special temporary class to deal with borders
        thread.classList.remove('reply-shown');
    }
}
