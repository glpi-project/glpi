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

import { GlpiFormRendererController } from '/js/modules/Forms/RendererController.js';
import { GlpiFormConditionEngine } from '/js/modules/Forms/Condition/Engine.js';
import { jest } from '@jest/globals';

const emptyVisibilityResults = (form_visibility) => ({
    form_visibility: form_visibility,
    sections_visibility: {},
    questions_visibility: {},
    comments_visibility: {},
});

const appendFixture = (withAltcha = true) => {
    $('body').append(`
        <form data-glpi-form-render-layout="single_page">
            <input type="text" name="test_input" />
            <button type="submit" data-glpi-form-renderer-action="submit"></button>
            ${withAltcha ? '<div data-glpi-form-renderer-altcha></div>' : ''}
        </form>
    `);
};

// Trigger the recompute flow (debounced by 400ms) and wait for the mocked
// async condition engine call to resolve.
const triggerRecompute = async () => {
    jest.useFakeTimers({ doNotFake: ['nextTick'] });
    $('input[name="test_input"]').trigger('input');
    jest.advanceTimersByTime(400);
    await new Promise(process.nextTick);
    jest.useRealTimers();
};

describe('GlpiFormRendererController', () => {
    let compute_visibility_spy;

    beforeEach(() => {
        $('body').empty();
        compute_visibility_spy = jest.spyOn(GlpiFormConditionEngine.prototype, 'computeVisiblity');
    });

    afterEach(() => {
        jest.clearAllMocks();
        jest.useRealTimers();
    });

    test('Altcha widget follows the submit button visibility', async () => {
        appendFixture();
        new GlpiFormRendererController('form', 1);

        const submit_button = document.querySelector('[data-glpi-form-renderer-action="submit"]');
        const altcha = document.querySelector('[data-glpi-form-renderer-altcha]');

        compute_visibility_spy.mockResolvedValue(emptyVisibilityResults(false));
        await triggerRecompute();

        expect(submit_button.hasAttribute('data-glpi-form-renderer-hidden-by-condition')).toBeTrue();
        expect(altcha.hasAttribute('data-glpi-form-renderer-hidden-by-condition')).toBeTrue();

        compute_visibility_spy.mockResolvedValue(emptyVisibilityResults(true));
        await triggerRecompute();

        expect(submit_button.hasAttribute('data-glpi-form-renderer-hidden-by-condition')).toBeFalse();
        expect(altcha.hasAttribute('data-glpi-form-renderer-hidden-by-condition')).toBeFalse();
    });

    test('Actions are enabled again when the conditions cannot be computed', async () => {
        appendFixture();
        new GlpiFormRendererController('form', 1);
        const submit_button = document.querySelector('[data-glpi-form-renderer-action="submit"]');

        // What the engine returns after a network error
        compute_visibility_spy.mockResolvedValue(undefined);
        await triggerRecompute();

        expect(submit_button.hasAttribute('disabled')).toBeFalsy();
        expect(submit_button.classList.contains('pointer-events-none')).toBeFalsy();
    });

    test.each([
        ['is refused by the conditions', emptyVisibilityResults(false), 0],
        ['cannot be checked', undefined, 0],
        ['is accepted by the conditions', emptyVisibilityResults(true), 1],
    ])('Outdated conditions are computed again before a submission that %s', async (_label, results, expected_submissions) => {
        appendFixture();
        new GlpiFormRendererController('form', 1);
        const ajax_spy = jest.spyOn($, 'ajax').mockResolvedValue({success: true});
        const post_spy = jest.spyOn($, 'post').mockResolvedValue({links_to_created_items: []});
        window.glpi_toast_info = jest.fn();

        compute_visibility_spy.mockResolvedValue(undefined);
        await triggerRecompute();
        compute_visibility_spy.mockClear();
        compute_visibility_spy.mockResolvedValue(results);

        $('[data-glpi-form-renderer-action="submit"]').trigger('click');
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(compute_visibility_spy).toHaveBeenCalledTimes(1);
        expect(post_spy).toHaveBeenCalledTimes(expected_submissions);
        expect($('[data-glpi-form-renderer-action="submit"]').hasClass('pointer-events-none')).toBeFalse();
        ajax_spy.mockRestore();
        post_spy.mockRestore();
    });

    test('Outdated conditions prevent going to the next section', async () => {
        $('body').append(`
            <form>
                <input type="text" name="test_input" />
                <section data-glpi-form-renderer-section="0" data-glpi-form-renderer-id="1"></section>
                <section class="d-none" data-glpi-form-renderer-section="1" data-glpi-form-renderer-id="2"></section>
                <button type="button" data-glpi-form-renderer-action="next-section"></button>
                <button type="button" class="d-none" data-glpi-form-renderer-action="submit"></button>
            </form>
        `);
        new GlpiFormRendererController('form', 1);
        const ajax_spy = jest.spyOn($, 'ajax').mockResolvedValue({success: true});

        compute_visibility_spy.mockResolvedValue(undefined);
        await triggerRecompute();
        $('[data-glpi-form-renderer-action="next-section"]').trigger('click');
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect($('[data-glpi-form-renderer-section="1"]').hasClass('d-none')).toBeTrue();

        compute_visibility_spy.mockResolvedValue({
            ...emptyVisibilityResults(true),
            sections_visibility: {2: false},
        });
        $('[data-glpi-form-renderer-action="next-section"]').trigger('click');
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect($('[data-glpi-form-renderer-section="1"]').hasClass('d-none')).toBeTrue();
        expect($('[data-glpi-form-renderer-action="submit"]').hasClass('d-none')).toBeFalse();
        expect(ajax_spy).not.toHaveBeenCalled();
        ajax_spy.mockRestore();
    });

    test('Missing altcha widget is ignored without error', async () => {
        appendFixture(false);
        new GlpiFormRendererController('form', 1);

        expect(document.querySelector('[data-glpi-form-renderer-altcha]')).toBeNull();

        compute_visibility_spy.mockResolvedValue(emptyVisibilityResults(false));
        await expect(triggerRecompute()).resolves.not.toThrow();

        const submit_button = document.querySelector('[data-glpi-form-renderer-action="submit"]');
        expect(submit_button.hasAttribute('data-glpi-form-renderer-hidden-by-condition')).toBeTrue();
    });
});
