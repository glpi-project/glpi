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

import { expect, Locator, Page } from "@playwright/test";
import type { Editor } from "@tiptap/core";
import path from 'path';
import { GlpiPage } from "./GlpiPage";
import { TipTapEditorHelper } from "../utils/TipTapEditorHelper";
import { SlashMenuHelper } from "../utils/SlashMenuHelper";
import { BubbleMenuHelper } from "../utils/BubbleMenuHelper";
import { TableEditorHelper } from "../utils/TableEditorHelper";
import { ReadModeCommentBubbleHelper } from "../utils/ReadModeCommentBubbleHelper";

const PENDING_ANCHOR_QUOTE_TEST_ID = 'pending-anchor-quote';

export class KnowbaseItemPage extends GlpiPage
{
    private _editorHelper: TipTapEditorHelper | null = null;
    private _slashMenuHelper: SlashMenuHelper | null = null;
    private _bubbleMenuHelper: BubbleMenuHelper | null = null;
    private _tableEditorHelper: TableEditorHelper | null = null;
    private _readModeCommentBubbleHelper: ReadModeCommentBubbleHelper | null = null;

    public readonly aside_resizer: Locator;
    public readonly side_panel: Locator;
    public readonly side_panel_close_button: Locator;
    public readonly add_comment_button: Locator;
    public readonly article: Locator;
    public readonly diagrams: Locator;
    public readonly diagram_tab: Locator;
    public readonly diagram_source_tab: Locator;
    public readonly diagram_panel: Locator;
    public readonly diagram_source_panel: Locator;
    public readonly notices: Locator;
    public readonly info_notice: Locator;
    public readonly info_notice_paragraphs: Locator;
    public readonly info_notice_code: Locator;
    public readonly info_notice_diagram: Locator;
    public readonly info_notice_diagram_tab: Locator;
    public readonly info_notice_diagram_source_tab: Locator;

    public constructor(page: Page)
    {
        super(page);
        this.aside_resizer = this.aside.getByRole('separator', { name: 'Resize articles list' });
        this.side_panel = page.getByTestId('side-panel');
        this.side_panel_close_button = this.side_panel.getByTestId('side-panel-close');
        this.add_comment_button = this.getButton('Add comment');
        this.article = page.getByRole('article');
        this.diagrams = page.getByRole('figure', { name: 'Diagram' });
        this.diagram_tab = page.getByRole('tab', { name: 'Diagram' });
        this.diagram_source_tab = page.getByRole('tab', { name: 'Source' });
        this.diagram_panel = page.getByRole('tabpanel', { name: 'Diagram' });
        this.diagram_source_panel = page.getByRole('tabpanel', { name: 'Source' });
        this.notices = page.getByRole('note');
        this.info_notice = page.getByRole('note', { name: 'Info notice' });
        this.info_notice_paragraphs = this.info_notice.getByRole('paragraph');
        this.info_notice_code = this.info_notice.getByRole('code');
        this.info_notice_diagram = this.info_notice.getByRole('figure', { name: 'Diagram' });
        this.info_notice_diagram_tab = this.info_notice.getByRole('tab', { name: 'Diagram' });
        this.info_notice_diagram_source_tab = this.info_notice.getByRole('tab', { name: 'Source' });
    }

    public get editor(): TipTapEditorHelper
    {
        if (!this._editorHelper) {
            this._editorHelper = new TipTapEditorHelper(this.page);
        }
        return this._editorHelper;
    }

    public get slashMenu(): SlashMenuHelper
    {
        if (!this._slashMenuHelper) {
            this._slashMenuHelper = new SlashMenuHelper(this.page, this.editor);
        }
        return this._slashMenuHelper;
    }

    public get bubbleMenu(): BubbleMenuHelper
    {
        if (!this._bubbleMenuHelper) {
            this._bubbleMenuHelper = new BubbleMenuHelper(this.page, this.editor);
        }
        return this._bubbleMenuHelper;
    }

    public get tableEditor(): TableEditorHelper
    {
        if (!this._tableEditorHelper) {
            this._tableEditorHelper = new TableEditorHelper(this.page, this.editor);
        }
        return this._tableEditorHelper;
    }

    public get readModeCommentBubble(): ReadModeCommentBubbleHelper
    {
        if (!this._readModeCommentBubbleHelper) {
            this._readModeCommentBubbleHelper = new ReadModeCommentBubbleHelper(this.page);
        }
        return this._readModeCommentBubbleHelper;
    }

    public get imageDialog(): Locator
    {
        return this.page.getByRole('dialog', { name: 'Insert/Edit Image' });
    }

    public get videoDialog(): Locator
    {
        return this.page.getByRole('dialog', { name: 'Insert video' });
    }

    public get linkDialog(): Locator
    {
        return this.page.getByRole('dialog', { name: 'Insert/Edit link' });
    }

    public get videoEmbedPlaceholders(): Locator
    {
        // VideoEmbedExtension nodeView wraps each placeholder in a role="figure"
        // labelled "<Provider> video" (or "Invalid video" for tampered nodes).
        return this.page.getByRole('figure', { name: /\bvideo$/i });
    }

    public get videoEmbedIframes(): Locator
    {
        // VideoEmbedRenderer emits iframes with title="<Provider> video player".
        return this.page.getByTitle(/video player$/i);
    }

    public get videoEmbedVideos(): Locator
    {
        // VideoEmbedRenderer emits direct <video> elements with title="Embedded video".
        return this.page.getByTitle('Embedded video');
    }

    public get subject(): Locator
    {
        // eslint-disable-next-line playwright/no-raw-locators -- Semantic data attribute used by ArticleController.js, not a test ID
        return this.page.locator('[data-glpi-kb-subject]');
    }

    public async goto(id: number): Promise<void>
    {
        await this.page.goto(
            `/front/knowbaseitem.form.php?id=${id}&forcetab=KnowbaseItem$1`,
            { waitUntil: 'domcontentloaded' }
        );
    }

    /**
     * Open the article in edit mode and select its image named `image_name`.
     */
    public async doSelectImageInEditMode(id: number, image_name: string): Promise<Locator>
    {
        await this.goto(id);
        await this.editor.enterEditMode();
        return this.editor.doSelectImage(image_name);
    }

    /**
     * The helpdesk FAQ view of an article, which renders the same aside as the
     * central knowledge base.
     */
    public async gotoFaq(id: number): Promise<void>
    {
        await this.page.goto(
            `/front/helpdesk.faq.php?id=${id}`,
            { waitUntil: 'domcontentloaded' }
        );
    }

    /**
     * The helpdesk FAQ entry point, which lands on the root article.
     */
    public async gotoFaqHome(): Promise<void>
    {
        await this.page.goto(
            '/front/helpdesk.faq.php',
            { waitUntil: 'domcontentloaded' }
        );
    }

    /**
     * The article header's dots menu trigger, scoped to avoid other "More
     * actions" menus (aside rows, comments); `.first()` picks the header's.
     */
    public get articleActionsMenu(): Locator
    {
        return this.page
            .getByTestId('kb-article')
            .getByRole('button', { name: 'More actions' })
            .first();
    }

    public async doToggleFaqStatus(): Promise<void>
    {
        const faq_toggle = this.getButton('Add to FAQ');
        const response_promise = this.page.waitForResponse(
            response => response.url().includes('/ToggleField')
        );
        await faq_toggle.click();
        await response_promise;
    }

    public async doToggleFavoriteStatus(): Promise<void>
    {
        const favorite_toggle = this.getButton('Add to favorites');
        const response_promise = this.page.waitForResponse(
            response => response.url().includes('/ToggleFavorite')
        );
        await favorite_toggle.click();
        await response_promise;
    }

    public get favoritesSection(): Locator
    {
        return this.page.getByTestId('kb-aside-favorites');
    }

    public getFavoriteArticle(title: string): Locator
    {
        return this.favoritesSection.getByRole('link', { name: title });
    }

    public get aside(): Locator
    {
        return this.page.getByRole('main').getByRole('complementary');
    }

    public getAsideTitle(): Locator
    {
        return this.aside.getByRole('heading', { name: 'Articles' });
    }

    public getAsideCollapseButton(): Locator
    {
        return this.aside.getByRole('button', { name: 'Collapse articles list' });
    }

    public getAsideExpandButton(): Locator
    {
        return this.aside.getByRole('button', { name: 'Show articles list' });
    }

    public async doCollapseAside(): Promise<void>
    {
        await this.getAsideCollapseButton().click();
    }

    public async doExpandAside(): Promise<void>
    {
        await this.getAsideExpandButton().click();
    }

    /** Focuses the resize handle and presses the given keys on it, modifiers included. */
    public async doPressOnAsideResizer(...keys: string[]): Promise<void>
    {
        await this.aside_resizer.focus();
        for (const key of keys) {
            await this.page.keyboard.press(key);
        }
    }

    /** Drags the resize handle so the aside is `width` px wide, measured from its left edge. */
    public async doDragAsideToWidth(width: number): Promise<void>
    {
        const aside_box = (await this.aside.boundingBox())!;
        const handle_box = (await this.aside_resizer.boundingBox())!;
        const y = handle_box.y + 100;
        await this.page.mouse.move(handle_box.x + handle_box.width / 2, y);
        await this.page.mouse.down();
        await this.page.mouse.move(aside_box.x + width, y, { steps: 5 });
        await this.page.mouse.up();
    }

    public async doResetAsideWidth(): Promise<void>
    {
        await this.aside_resizer.dblclick();
    }

    public getAsideTreeArticleRow(id: number): Locator
    {
        return this.aside.locator(`[data-glpi-kb-aside-tree] [data-glpi-kb-article-id="${id}"]`);
    }

    public getFavoriteArticleRow(id: number): Locator
    {
        return this.favoritesSection.locator(`[data-glpi-kb-article-id="${id}"]`);
    }

    public getAsideTreeArticleLine(id: number): Locator
    {
        // eslint-disable-next-line playwright/no-raw-locators -- using scope
        return this.getAsideTreeArticleRow(id).locator(':scope > .article-line');
    }

    /**
     * The title link of an article row in the aside tree. Scoped to the row's
     * own line, so a nested child row's link is never returned instead.
     */
    public getAsideTreeArticleTitleLink(id: number): Locator
    {
        // eslint-disable-next-line playwright/no-raw-locators -- using scope
        return this.getAsideTreeArticleLine(id).locator(':scope > a');
    }

    /**
     * The illustration slot (`<use>` element for a native icon) of an article
     * row in the aside tree.
     */
    public getAsideTreeArticleIllustration(id: number): Locator
    {
        return this.getAsideTreeArticleLine(id)
            .getByTestId('kb-illustration')
            .getByTestId('illustration-use')
        ;
    }

    /**
     * The illustration slot (`<use>` element for a native icon) of an article
     * row in the aside favorites section.
     */
    public getFavoriteArticleIllustration(id: number): Locator
    {
        return this.getFavoriteArticleRow(id)
            .getByTestId('kb-illustration')
            .getByTestId('illustration-use')
        ;
    }

    /**
     * The "create a child article" (+) trigger of an article in the aside tree.
     */
    public getAsideArticleAddChildTrigger(id: number): Locator
    {
        return this.getAsideTreeArticleLine(id).getByTitle('Create a child article');
    }

    /**
     * The dots menu trigger button of an article in the aside tree.
     */
    public getAsideArticleMenuTrigger(id: number): Locator
    {
        return this.getAsideTreeArticleLine(id).getByRole('button', { name: 'More actions' });
    }

    /**
     * Open the (lazy-loaded) dots menu of an article in the aside tree.
     */
    public async doOpenAsideArticleMenu(id: number): Promise<void>
    {
        await this.getAsideTreeArticleLine(id).hover();
        await this.getAsideArticleMenuTrigger(id).click();
        // The aside menu content is lazy-loaded; wait until it is rendered.
        await expect(this.getAsideArticleAction(id, 'Add to favorites')).toBeVisible();
    }

    /**
     * An action button inside an aside tree article's dots menu.
     */
    public getAsideArticleAction(id: number, name: string): Locator
    {
        return this.getAsideTreeArticleLine(id).getByRole('button', { name });
    }

    /**
     * An aside tree article row's (lazy) actions menu, queryable while its
     * dropdown stays closed (no accessible role, unlike getAsideArticleAction()).
     */
    public getAsideArticleActionsMenu(id: number): Locator
    {
        // eslint-disable-next-line playwright/no-raw-locators -- no accessible role while the dropdown is closed
        return this.getAsideTreeArticleLine(id).locator('[data-glpi-kb-actions-menu]');
    }

    /**
     * A button in an aside row's lazy actions menu, hidden until the dropdown opens.
     */
    public getAsideArticleActionsMenuButton(id: number, name: string): Locator
    {
        return this.getAsideArticleActionsMenu(id)
            .getByRole('button', { name, includeHidden: true });
    }

    public async doToggleAsideFavorite(id: number): Promise<void>
    {
        const response_promise = this.page.waitForResponse(
            response => response.url().includes('/ToggleFavorite')
        );
        await this.getAsideArticleAction(id, 'Add to favorites').click();
        await response_promise;
    }

    public async doToggleAsideFaq(id: number): Promise<void>
    {
        const response_promise = this.page.waitForResponse(
            response => response.url().includes('/ToggleField')
        );
        await this.getAsideArticleAction(id, 'Add to FAQ').click();
        await response_promise;
    }

    public async doDeleteAsideArticle(id: number): Promise<void>
    {
        await this.getAsideArticleAction(id, 'Delete article').click();

        const confirm_button = this.page.getByRole('button', { name: 'Delete', exact: true });
        await expect(confirm_button).toBeVisible();

        const response_promise = this.page.waitForResponse(
            response => response.url().includes('/Delete')
        );
        await confirm_button.click();
        await response_promise;
    }

    /**
     * "Add to favorites" toggles currently visible in the aside, i.e. inside an
     * open dots menu. Used to assert that only a single menu is open at a time.
     */
    public get openAsideFavoriteToggles(): Locator
    {
        return this.aside
            .getByRole('button', { name: 'Add to favorites' })
            .filter({ visible: true });
    }

    public get childEntitiesCheckbox(): Locator
    {
        return this.page.getByRole('checkbox', { name: 'Child entities' });
    }

    public async doToggleChildEntities(): Promise<void>
    {
        // Wait for ArticleController to finish initialization (it removes pe-none after attaching all listeners)
        // eslint-disable-next-line playwright/no-raw-locators -- No semantic alternative for article container
        await this.page.locator('[data-glpi-knowbase-article]:not(.pe-none)').waitFor();
        await this.childEntitiesCheckbox.click();
    }

    public async doOpenCommentsPanel(): Promise<void>
    {
        await this.articleActionsMenu.click();
        await this.getButton('Comments').click();
    }

    public async doCloseSidePanel(): Promise<void>
    {
        await this.side_panel_close_button.click();
        await expect(this.side_panel).toBeHidden();
    }

    public async doAddComment(content: string): Promise<void>
    {
        await this.getNewCommentTextarea().fill(content);
        await this.add_comment_button.click();
    }

    /**
     * Wait for ArticleController's init, including highlight marks (same
     * `pe-none` readiness signal as doToggleChildEntities/waitForAsideReady).
     */
    public async waitForArticleReady(): Promise<void>
    {
        // eslint-disable-next-line playwright/no-raw-locators -- no semantic alternative for article container
        await this.page.locator('[data-glpi-knowbase-article]:not(.pe-none)').waitFor();
    }

    /**
     * Enter translation mode and wait until it is usable. ArticleController
     * shows the alert first, then loads the current translation, and only
     * enables edit mode once that load resolves: acting in between either
     * no-ops (the title is not editable yet) or gets overwritten by the load.
     */
    public async doEnterTranslationMode(): Promise<void>
    {
        await this.page.getByTestId('translations-count').click();
        await expect(this.page.getByTestId('translation-mode-alert')).toBeVisible();
        await expect(this.subject).toHaveClass(/is-editing/);
    }

    /**
     * Pick a language in translation mode and wait for its content to be
     * loaded. The change handler makes the title read-only while it fetches the
     * translation, then rewrites both the title and the editor with the
     * response, so anything typed before it resolves is lost.
     */
    public async doSelectTranslationLanguage(language: string): Promise<void>
    {
        await this.page
            .getByTestId('translation-language-select')
            .selectOption(language);
        await expect(this.subject).toHaveAttribute('contenteditable', 'true');
    }

    public getCommentByContent(content: string): Locator
    {
        return this.page.getByText(content).filter({
            'visible': true,
        });
    }

    public getCommentsCounter(): Locator
    {
        return this.page.getByTestId('comments-counter');
    }

    public getNoCommentsMessage(): Locator
    {
        return this.page.getByText('No comments yet.');
    }

    public getComment(content: string): Locator
    {
        return this.page.getByTestId('comment').filter({
            hasText: content
        });
    }

    /**
     * Select `text` in the read-only article content (outside edit mode) to
     * trigger the ReadModeSelectionBubble. Uses a scripted Range instead of a
     * triple-click, which doesn't reliably confine to one paragraph.
     */
    public async selectTextInReadMode(text: string): Promise<void>
    {
        await this.waitForArticleReady();
        await this.selectTextIn('[data-glpi-kb-content]', text);
    }

    /**
     * Select `text` in TipTap's document so the next keystroke can use the selection
     * immediately, even if the editor redraws its comment highlights.
     */
    public async selectTextInEditMode(text: string): Promise<void>
    {
        const editor = this.editor.getEditor();
        await expect(editor).toHaveAttribute('contenteditable', 'true');

        await editor.evaluate((element, needle) => {
            const tiptap = (element as HTMLElement & { editor: Editor }).editor;
            let from: number | undefined;
            tiptap.state.doc.descendants((node, pos) => {
                if (from !== undefined) {
                    return false;
                }
                const index = node.text?.indexOf(needle) ?? -1;
                if (index >= 0) {
                    from = pos + index;
                }
                return true;
            });
            if (from === undefined) {
                throw new Error(`Could not find "${needle}" in the editor`);
            }

            tiptap.view.focus();
            tiptap.commands.setTextSelection({ from, to: from + needle.length });
        }, text);
    }

    public async doShowDiagram(): Promise<void>
    {
        await this.diagram_tab.click();
    }

    public async doShowDiagramSource(): Promise<void>
    {
        await this.diagram_source_tab.click();
    }

    /**
     * Show the diagram source and wait for the caret, which the editor moves
     * into it on the next frame only.
     */
    public async doPlaceCaretInDiagramSource(): Promise<void>
    {
        await this.diagram_source_tab.click();
        await expect(this.editor.getEditor()).toBeFocused();
    }

    /**
     * Remove `text` with the keyboard, which leaves the caret in the block it was in.
     */
    public async doEraseTextInEditMode(text: string): Promise<void>
    {
        await this.doPlaceCaretInEditMode(text, 'end');
        for (let i = 0; i < text.length; i++) {
            await this.editor.pressKey('Backspace');
        }
    }

    /**
     * Put the caret at the start or the end of `text` inside the editor.
     */
    public async doPlaceCaretInEditMode(text: string, at: 'start' | 'end'): Promise<void>
    {
        await this.editor.contentContainer.getByRole('textbox').focus();
        await this.selectTextIn('.ProseMirror[contenteditable="true"]', text, at);
    }

    /**
     * Select from the start of `from` to the end of `to`, then copy with the keyboard.
     * Requires the clipboard permissions on the browser context.
     */
    public async doCopyInReadMode(from: Locator, to: Locator): Promise<{ html: string, text: string }>
    {
        await this.waitForArticleReady();
        await this.page.evaluate(() => navigator.clipboard.writeText(''));
        const end = await to.elementHandle();
        await from.evaluate((start, end_element) => {
            const range = document.createRange();
            range.setStart(start, 0);
            range.setEnd(end_element!, end_element!.childNodes.length);
            document.getSelection()?.removeAllRanges();
            document.getSelection()?.addRange(range);
        }, end);
        await this.page.keyboard.press('ControlOrMeta+c');

        return this.page.evaluate(async () => {
            const [item] = await navigator.clipboard.read();
            const read = async (type: string) => (item.types.includes(type) ? (await item.getType(type)).text() : '');
            return { html: await read('text/html'), text: await read('text/plain') };
        });
    }

    public async doPasteInEditMode(): Promise<void>
    {
        await this.editor.getEditor().focus();
        await this.page.keyboard.press('ControlOrMeta+v');
    }

    /**
     * Scripted Range shared by the read-mode and edit-mode selection helpers.
     */
    private async selectTextIn(
        container_selector: string,
        text: string,
        collapse_to: 'start' | 'end' | null = null,
    ): Promise<void>
    {
        await this.page.evaluate(({ selector, needle, collapse }) => {
            const container = document.querySelector(selector);
            if (!container) {
                return;
            }
            const walker = document.createTreeWalker(container, NodeFilter.SHOW_TEXT);
            let node = walker.nextNode();
            while (node) {
                const idx = (node.nodeValue ?? '').indexOf(needle);
                if (idx !== -1) {
                    const range = document.createRange();
                    range.setStart(node, idx);
                    range.setEnd(node, idx + needle.length);
                    if (collapse !== null) {
                        range.collapse(collapse === 'start');
                    }
                    const selection = window.getSelection();
                    if (!selection) {
                        return;
                    }
                    selection.removeAllRanges();
                    selection.addRange(range);
                    document.dispatchEvent(new Event('selectionchange'));
                    return;
                }
                node = walker.nextNode();
            }
        }, { selector: container_selector, needle: text, collapse: collapse_to });
    }

    /**
     * Select the paragraph containing `text` the way a triple-click does, with
     * Range boundaries on the element instead of on a text node.
     */
    public async selectWholeParagraphInReadMode(text: string): Promise<void>
    {
        await this.waitForArticleReady();
        await this.page.evaluate((needle) => {
            const paragraph = [...document.querySelectorAll('[data-glpi-kb-content] p')]
                .find((candidate) => (candidate.textContent ?? '').includes(needle));
            const selection = window.getSelection();
            if (!paragraph || !selection) {
                return;
            }
            const range = document.createRange();
            range.selectNodeContents(paragraph);
            selection.removeAllRanges();
            selection.addRange(range);
            document.dispatchEvent(new Event('selectionchange'));
        }, text);
    }

    /**
     * All comment-anchor highlights currently rendered in the article content.
     */
    public getCommentHighlights(): Locator
    {
        return this.page.getByRole('article').getByRole('button', { name: 'View comment' });
    }

    public getCommentHighlightByText(text: string): Locator
    {
        return this.getCommentHighlights().filter({ hasText: text });
    }

    /**
     * Read as a computed style: filtering on a class would need a raw locator.
     */
    public async getCommentHighlightThickness(text: string): Promise<string>
    {
        return this.getCommentHighlightByText(text)
            .evaluate((el) => getComputedStyle(el).textDecorationThickness);
    }

    /**
     * Computed underline thickness of every highlight fragment, in document order.
     */
    public async getCommentHighlightThicknesses(): Promise<string[]>
    {
        return this.getCommentHighlights().evaluateAll(
            (els) => els.map((el) => getComputedStyle(el).textDecorationThickness)
        );
    }

    /**
     * Anchor quotes currently displayed on comment threads in the side panel.
     */
    public getCommentAnchorQuotes(): Locator
    {
        // eslint-disable-next-line playwright/no-raw-locators -- Semantic data attribute used by CommentsPanelController.js, not a test ID
        return this.page.locator('[data-glpi-comments]')
            .getByRole('blockquote')
            .filter({ visible: true });
    }

    public getPendingAnchorQuote(): Locator
    {
        return this.page.getByTestId(PENDING_ANCHOR_QUOTE_TEST_ID).filter({ visible: true });
    }

    public async getPendingAnchorQuoteWhenPanelLoads(): Promise<string | null>
    {
        return this.page.evaluate((testId) => new Promise<string | null>((resolve) => {
            document.addEventListener('glpi:kb:panel-loaded', (event) => {
                const panel = event.target as HTMLElement;
                // Read after the load listeners run, while the panel can still be opening.
                queueMicrotask(() => {
                    const quote = panel.querySelector(`[data-testid="${testId}"]`);
                    resolve(quote?.textContent ?? null);
                });
            }, { once: true });
        }), PENDING_ANCHOR_QUOTE_TEST_ID);
    }

    /**
     * Addressed by text because the comment id is not known to the test.
     */
    public getCommentThreadByContent(content: string): Locator
    {
        return this.page.getByTestId(/^comment-thread-/)
            .filter({ hasText: content })
            .filter({ visible: true });
    }

    public getNewCommentTextarea(): Locator
    {
        return this.page.getByPlaceholder("Add a comment...");
    }

    public getCommentsCountButton(): Locator
    {
        return this.page.getByTestId('comments-count');
    }

    public async doOpenCommentsPanelFromHeader(): Promise<void>
    {
        await this.getCommentsCountButton().click();
    }

    public async doSelectFilesForKbUpload(files: string[], modal: Locator): Promise<void>
    {
        const filePaths = files.map(file => path.join(__dirname, `../../fixtures/${file}`));

        // Use filechooser event - click the label to trigger the hidden file input
        const fileChooserPromise = this.page.waitForEvent('filechooser');
        await modal.getByText('Drop files here or click to browse').click();
        const fileChooser = await fileChooserPromise;
        await fileChooser.setFiles(filePaths);

        // Wait for files to be processed and appear in preview
        await expect(modal.getByRole('listitem')).toHaveCount(files.length);

        // Wait for all uploads to tmp to complete (button becomes enabled)
        await expect(modal.getByRole('button', { name: 'Upload Documents' })).toBeEnabled();
    }

    public async doAddFileToKbUploadArea(file: string, modal: Locator): Promise<void>
    {
        await this.doSelectFilesForKbUpload([file], modal);
        await modal.getByRole('button', { name: 'Upload Documents' }).click();
        await expect(modal).toBeHidden();
        // Wait for page reload after upload
        await this.page.waitForLoadState('load');
    }

    public async doAddFilesToKbUploadArea(files: string[], modal: Locator): Promise<void>
    {
        await this.doSelectFilesForKbUpload(files, modal);
        await modal.getByRole('button', { name: 'Upload Documents' }).click();
        await expect(modal).toBeHidden();
        // Wait for page reload after upload
        await this.page.waitForLoadState('load');
    }

    public async doEnableSchedulePanel(): Promise<void>
    {
        await this.articleActionsMenu.click();
        await this.getButton('Schedule visibility').click();
        await expect(this.page.getByTestId('schedule-panel')).toBeVisible();
    }

    public async doApplyVisibilityDates(): Promise<void>
    {
        // Save values
        await this.page.getByTestId('schedule-apply-btn').click();
        await expect(this.getAlert('Visibility dates updated')).toBeVisible();
    }

    public getVisibilityDatesIndicator(): Locator
    {
        return this.getLink("Scheduled");
    }

    public async doOpenVisibilityModal(): Promise<void>
    {
        await this.articleActionsMenu.click();
        await this.getButton('Permissions').click();
    }

    public getVisibilityModal(): Locator
    {
        return this.page.getByRole('dialog');
    }

    public getScheduledStartDateInput(): Locator
    {
        return this.page.getByPlaceholder('No start date').filter({visible: true});
    }

    public getScheduledEndDateInput(): Locator
    {
        return this.page.getByPlaceholder('No end date').filter({visible: true});
    }

    public async doOpenHistoryPanel(): Promise<void>
    {
        await this.articleActionsMenu.click();
        await this.getButton('History').click();
    }

    public getHistoryEvents(): Locator
    {
        return this.page.getByTestId('history-event').filter({visible: true});
    }

    public getHistoryEventByText(text: string): Locator
    {
        return this.getHistoryEvents().filter({hasText: text});
    }

    /**
     * The scrollable list holding the history events. Events are loaded one
     * page at a time as the end of this list is reached.
     */
    public getHistoryList(): Locator
    {
        return this.page.getByTestId('history-list').filter({visible: true});
    }

    /**
     * Marker rendered after the last loaded event, as long as another page of
     * events remains to be loaded.
     */
    public getHistoryLoadMoreMarker(): Locator
    {
        return this.getHistoryList().getByTestId('history-load-more');
    }

    public async doScrollToHistoryListEnd(): Promise<void>
    {
        await this.getHistoryList().evaluate(
            (element) => element.scrollTop = element.scrollHeight
        );
    }

    public getAsideCategory(title: string): Locator
    {
        return this.page.getByRole('group', { name: title });
    }

    public getAsideCategoryToggle(title: string): Locator
    {
        return this.page.getByRole('button', { name: title, exact: true });
    }

    public getAsideCategoryArticle(
        category_title: string,
        article_title: string
    ): Locator {
        return this.getAsideCategory(category_title).getByRole('link', {
            name: article_title
        });
    }

    public getAsideCategoryCreateInput(category_title: string): Locator
    {
        return this.getAsideCategory(category_title).getByPlaceholder('New article...');
    }

    /**
     * An article's own title link within its aside tree node (as opposed to a
     * child article's link, or the "+" add-child link). Every node (leaf or
     * not, as long as article creation is allowed) has exactly one of these,
     * so it is a safe hover/click target regardless of whether the article
     * has a fold toggle (which renders when it already has children, and never
     * on the root article).
     */
    public getAsideArticleTitleLink(title: string): Locator
    {
        return this.getAsideCategory(title).getByRole('link', { name: title, exact: true });
    }

    /**
     * The "+" button that creates a child article under the given (parent)
     * article's aside tree node. Hidden until the node's header is hovered
     * or focused (see `_kb.scss`), hence exposed separately from
     * `getAsideCategoryArticle()`.
     */
    public getAsideCategoryAddButton(title: string): Locator
    {
        return this.getAsideCategory(title).getByRole('button', {
            name: new RegExp(`Create an article under ${title}`, 'i'),
        });
    }

    /**
     * Hover an article's aside row until its "+" add-child button is actually
     * revealed. The button is only shown while the row is hovered or focused,
     * and the tree still moves under the pointer after init (current article
     * scrolled into view, children lazy loaded, inline input inserted and
     * removed): such a reflow drops the hover state without emitting any
     * further mouse event, so a single `hover()` is not enough.
     */
    public async doRevealAsideCategoryAddButton(title: string): Promise<void>
    {
        await expect(async () => {
            await this.getAsideArticleTitleLink(title).hover();
            await expect(this.getAsideCategoryAddButton(title)).toBeVisible({
                timeout: 1000,
            });
        }).toPass();
    }

    public async doToggleAsideCategory(title: string): Promise<void>
    {
        await this.getAsideCategoryToggle(title).click();
    }

    /**
     * Unfold an article of the aside tree, unless it already is unfolded. The
     * tree is folded by default, so a nested row has to be revealed before it
     * can be interacted with.
     */
    public async doExpandAsideCategory(title: string): Promise<void>
    {
        const toggle = this.getAsideCategoryToggle(title);
        if (await toggle.getAttribute('aria-expanded') === 'false') {
            await toggle.click();
        }
    }

    /**
     * Toggle an article and wait for its fold state to be persisted server-side.
     * Persistence is a fire-and-forget POST, so callers that reload right after
     * toggling must wait for it, otherwise the reload can abort the in-flight
     * request and the server renders stale state.
     */
    public async doToggleAsideCategoryAndWaitForPersist(title: string): Promise<void>
    {
        await Promise.all([
            this.page.waitForResponse(
                (response) =>
                    /\/Knowbase\/Aside\/Article\/\d+\/Fold$/.test(response.url())
                    && response.request().method() === 'POST'
                    && response.ok()
            ),
            this.doToggleAsideCategory(title),
        ]);
    }

    /**
     * Wait until the aside controller has finished initializing. It signals
     * readiness by removing the `pe-none` class from the search input once all
     * listeners (search, category toggle, actions) are attached, so interacting
     * before this can silently no-op.
     */
    public async waitForAsideReady(): Promise<void>
    {
        await expect(this.asideSearchInput).not.toHaveClass(/pe-none/);
    }

    /**
     * The root-level container of the aside article tree.
     */
    public get asideTree(): Locator
    {
        return this.page.getByTestId('aside-tree');
    }

    public get asideSearchInput(): Locator
    {
        return this.page.getByLabel('Search articles');
    }

    public get asideNoResultsMessage(): Locator
    {
        return this.page.getByText("No articles found.");
    }

    public async doSearchAside(term: string): Promise<void>
    {
        // Click on the input to make sure the js script is ready, before that
        // it won't be clickable.
        await this.asideSearchInput.click();
        await this.asideSearchInput.fill(term);
    }

    public get asideSearchClearButton(): Locator
    {
        return this.page.getByRole('main')
            .getByRole('complementary')
            .getByLabel('Clear search')
        ;
    }

    public async doClearAsideSearch(): Promise<void>
    {
        await this.asideSearchInput.clear();
    }

    public async doClickAsideSearchClear(): Promise<void>
    {
        await this.asideSearchClearButton.click();
    }

    public getAsideArticlesList(): Locator
    {
        return this.aside.getByRole('list', { name: 'All articles' });
    }

    /**
     * Drags an article row onto another one. The move is driven with real
     * mouse events because the controller listens to pointer events, not to
     * the HTML5 drag and drop API.
     */
    public async doDragArticleOnto(
        source_title: string,
        target_title: string
    ): Promise<void> {
        await this.dragTo(
            this.getAsideArticleTitleLink(source_title),
            this.getAsideArticleTitleLink(target_title)
        );
    }

    /**
     * Drags an article to the free area below the tree, i.e. inside the tree
     * container but on no row. The rows tile the whole articles list, so its
     * centre is never empty space: the drop must aim at the area left below it.
     */
    public async doDragArticleBelowTheTree(source_title: string): Promise<void>
    {
        await this.dragToPoint(this.getAsideArticleTitleLink(source_title), async () => {
            // Scroll to the last link so the list's full-content bottom edge is on screen.
            const list_locator = this.getAsideArticlesList();
            await list_locator.getByRole('link').last().scrollIntoViewIfNeeded();
            const list = await list_locator.boundingBox();
            if (list === null) {
                throw new Error('Cannot drag: the aside tree is not visible');
            }

            return { x: list.x + list.width / 2, y: list.y + list.height + 8 };
        });
    }

    /**
     * Drops an article on one of a target row's three bands: its edges mean
     * "become its sibling", its middle "become its child".
     *
     * The row is 25.5px tall so each edge band is 6.4px, but the link is inset
     * by ~2.15px, leaving 4.25px of usable depth: 2px in from the link's own
     * edge sits in the middle of that margin.
     */
    public async doDropOnBand(
        source_title: string,
        target_title: string,
        band: 'top' | 'middle' | 'bottom'
    ): Promise<void> {
        const target = this.getAsideArticleTitleLink(target_title);
        await this.dragToPoint(this.getAsideArticleTitleLink(source_title), async () => {
            const to = await this.centerInAside(target);

            const offset = {
                top: 2,
                middle: to.height / 2,
                bottom: to.height - 2,
            }[band];

            return { x: to.x + to.width / 2, y: to.y + offset };
        });
    }

    private async dragTo(source: Locator, target: Locator): Promise<void>
    {
        await this.dragToPoint(source, async () => {
            const to = await this.centerInAside(target);
            return { x: to.x + to.width / 2, y: to.y + to.height / 2 };
        });
    }

    /**
     * Box of a tree row, centred in the aside first.
     */
    private async centerInAside(
        target: Locator
    ): Promise<{ x: number, y: number, width: number, height: number }> {
        await target.evaluate((element) => element.scrollIntoView({ block: 'center' }));
        const box = await target.boundingBox();
        if (box === null) {
            throw new Error('Cannot drag: target is not visible');
        }

        return box;
    }

    // boundingBox() never scrolls, so callers scroll into view first;
    // the destination is resolved last since grabbing the source can move it.
    private async dragToPoint(
        source: Locator,
        resolveTo: () => Promise<{ x: number, y: number }>
    ): Promise<void> {
        await source.scrollIntoViewIfNeeded();
        const from = await source.boundingBox();
        if (from === null) {
            throw new Error('Cannot drag: source is not visible');
        }

        await this.page.mouse.move(from.x + from.width / 2, from.y + from.height / 2);
        await this.page.mouse.down();
        // Crosses the 5px arming threshold before the destination is resolved.
        await this.page.mouse.move(from.x + from.width / 2 + 20, from.y + from.height / 2);

        // The tree can scroll under the pointer between two moves, so one
        // measurement is not enough: correct until two of them agree.
        let to = await resolveTo();
        await this.page.mouse.move(to.x, to.y, { steps: 10 });
        for (let attempt = 0; attempt < 10; attempt++) {
            const next = await resolveTo();
            if (Math.abs(next.x - to.x) < 1 && Math.abs(next.y - to.y) < 1) {
                await this.page.mouse.up();
                return;
            }
            await this.page.mouse.move(next.x, next.y);
            to = next;
        }

        throw new Error('Cannot drag: the destination never settled');
    }

    /**
     * Drags the occurrence of an article that sits under a given parent, as
     * opposed to any of its other occurrences elsewhere in the tree.
     */
    public async dragOccurrenceOnto(
        parent_title: string,
        source_title: string,
        target_title: string
    ): Promise<void> {
        await this.dragTo(
            this.getAsideCategoryArticle(parent_title, source_title),
            this.getAsideArticleTitleLink(target_title)
        );
    }

    /**
     * Drags an (unambiguous) article onto the specific occurrence of another
     * article that sits under a given parent, as opposed to any of that
     * other article's occurrences elsewhere in the tree.
     */
    public async dragOntoOccurrence(
        source_title: string,
        target_parent_title: string,
        target_title: string
    ): Promise<void> {
        await this.dragTo(
            this.getAsideArticleTitleLink(source_title),
            this.getAsideCategoryArticle(target_parent_title, target_title)
        );
    }

    /**
     * The search results list, which stands in for the tree while a search is
     * active.
     */
    public get asideSearchResults(): Locator
    {
        return this.aside.getByTestId('kb-search-results');
    }

    /**
     * Every result row. The "load more" marker closing a page is a status
     * message, not an item of the list, so it is not one of these.
     */
    public get asideSearchResultRows(): Locator
    {
        return this.asideSearchResults.getByRole('listitem');
    }

    public getAsideSearchResultRow(id: number): Locator
    {
        return this.asideSearchResults.getByTestId(`kb-search-result-${id}`);
    }

    public getAsideSearchResultExcerpt(id: number): Locator
    {
        return this.getAsideSearchResultRow(id).getByTestId('kb-search-result-excerpt');
    }

    /**
     * The marker closing a page of results, swapped for the next page as it
     * comes into view.
     */
    public get asideSearchLoadMore(): Locator
    {
        return this.page.getByTestId('kb-search-load-more');
    }

    /**
     * The marker's "loading" state, shown only while a page is on its way.
     */
    public get asideSearchLoadMoreLoading(): Locator
    {
        return this.asideSearchLoadMore.getByText('Loading...');
    }

    /**
     * The marker's error state, shown when a page could not be loaded.
     */
    public get asideSearchLoadMoreError(): Locator
    {
        return this.asideSearchLoadMore.getByText('The next results could not be loaded.');
    }

    /**
     * The rendered tree, kept in place (hidden) while the search results stand
     * in for it.
     */
    public get asideRenderedTree(): Locator
    {
        return this.asideTree.getByTestId('kb-aside-tree-list');
    }

    /**
     * Scroll the results to their end, which is what asks for the next page.
     */
    public async doScrollAsideSearchResultsToEnd(): Promise<void>
    {
        await this.asideTree.evaluate((el) => el.scrollTo(0, el.scrollHeight));
    }

    /**
     * Scroll the results back to their start, which takes the marker closing
     * the page out of view.
     */
    public async doScrollAsideSearchResultsToStart(): Promise<void>
    {
        await this.asideTree.evaluate((el) => el.scrollTo(0, 0));
    }

    /**
     * Open the header "Share" popover and wait for its lazily-loaded content
     * to be ready.
     */
    public async openSharePopover(): Promise<void>
    {
        await this.getButton('Share').click();
        await expect(this.publishSwitch()).toBeVisible();
    }

    public publishSwitch(): Locator
    {
        return this.page.getByRole('switch', { name: 'Publish to web' });
    }

    public shareLink(): Locator
    {
        return this.page.getByLabel('Public link');
    }

    public copyLinkButton(): Locator
    {
        return this.page.getByRole('button', { name: 'Copy link' });
    }

    /**
     * Read the full share URL (with secret) via the copy button. The field can be
     * visually truncated, so the copy affordance is the reliable way to get the
     * whole link. Requires the clipboard permissions on the browser context.
     */
    public async copiedShareUrl(): Promise<string>
    {
        // Clear first so we never read a stale value from a previous copy (the
        // copy handler writes asynchronously, e.g. right after a regenerate).
        await this.page.evaluate(() => navigator.clipboard.writeText(''));
        await this.copyLinkButton().click();
        await expect
            .poll(() => this.page.evaluate(() => navigator.clipboard.readText()))
            .toContain('/Share/');
        return this.page.evaluate(() => navigator.clipboard.readText());
    }

    public regenerateButton(): Locator
    {
        return this.page.getByRole('button', { name: 'Regenerate link' });
    }

    /**
     * Confirm the "Regenerate link" danger dialog opened by regenerateButton().
     */
    public async confirmRegenerate(): Promise<void>
    {
        await this.page.getByRole('button', { name: 'Regenerate', exact: true }).click();
    }

    public async gotoHeading(id: number, hash: string): Promise<void>
    {
        await this.page.goto(`/front/knowbaseitem.form.php?id=${id}#${hash}`);
    }

    /**
     * The button that shows the table of contents column, or its dropdown
     * when the column has no space.
     */
    public get tocToggle(): Locator
    {
        return this.page.getByRole('button', { name: 'Table of contents' });
    }

    /**
     * The table of contents, in the column or in the dropdown.
     */
    public get toc(): Locator
    {
        return this.page.getByRole('navigation', { name: 'Table of contents' });
    }

    public get tocEmptyMessage(): Locator
    {
        return this.page.getByText('This article has no headings.');
    }

    public getTocLink(name: string): Locator
    {
        return this.toc.getByRole('link', { name });
    }

    /**
     * A link of the table of contents, also while the list is closed. The
     * column and the dropdown hold the same links: this is the first one.
     */
    public getClosedTocLink(name: string): Locator
    {
        return this.page
            .getByRole('navigation', { name: 'Table of contents', includeHidden: true })
            .getByRole('link', { name, includeHidden: true })
            .first();
    }

    public getHeadingCopyLink(heading: string): Locator
    {
        return this.getHeading(heading).getByRole('link', { name: 'Copy link to this section' });
    }

    public async doToggleTableOfContents(): Promise<void>
    {
        await this.tocToggle.click();
    }

    public async doPressTableOfContentsShortcut(): Promise<void>
    {
        await this.page.keyboard.press('Control+Alt+KeyH');
    }

    public async doCopyHeadingLink(heading: string): Promise<void>
    {
        await this.getHeading(heading).hover();
        await this.getHeadingCopyLink(heading).click();
    }

    /**
     * The FAQ icons that open an article embedded in the form of another item.
     */
    public get embeddedArticleToggles(): Locator
    {
        return this.page.getByTitle('Knowledge base');
    }

    public async doOpenEmbeddedArticle(): Promise<void>
    {
        await this.embeddedArticleToggles.first().click();
        await expect(this.tocToggle).toBeVisible();
    }

    /**
     * Scroll the article, or the element around it, to put the heading at the top.
     */
    public async doScrollToHeading(heading: string): Promise<void>
    {
        await this.getHeading(heading).evaluate((element) => element.scrollIntoView({ block: 'start' }));
    }
}

