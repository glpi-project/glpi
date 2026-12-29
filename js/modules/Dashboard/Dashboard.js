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

/* eslint prefer-template: 0 */
/* global GridStack, GoInFullscreen, GoOutFullscreen, EasyMDE, getUuidV4, _, sortable */
/* global glpi_ajax_dialog, glpi_close_all_dialogs, glpi_toast_info, glpi_toast_error */

window.GLPI = window.GLPI || {};
window.GLPI.Dashboard = {
    /**
     * @var {Object<string, GLPIDashboard>} dashboards
     */
    dashboards: {},

    /**
     * @return {GLPIDashboard}
     */
    getActiveDashboard: function () {
        let current_dashboard_index = "";

        $.each(this.dashboards, (index, dashboard) => {
            if ($(dashboard.elem_dom).is(':visible')) {
                current_dashboard_index = index;
                return false; // Break
            }
        });

        return this.dashboards[current_dashboard_index];
    },

    /**
     * Build the CSV content of a chart: one line per item (pie, sunburst) or per category (bars, lines)
     * one column per series
     *
     * @param {Object} option ECharts options of the chart
     * @param {string} delimiter
     * @param {{name: string, value: string}} headers
     * @return {string}
     */
    getChartCsv: function (option, delimiter, headers) {
        const to_array = (value) => [].concat(value ?? []);
        const get_value = (item) => (item !== null && typeof item === 'object') ? (item.value ?? '') : (item ?? '');
        const escape = (field) => {
            if (typeof field === 'number') {
                return String(field);
            }
            let text = String(field);
            // Avoid formulas execution when the file is opened in a spreadsheet
            if (/^[=+\-@\t\r]/.test(text)) {
                text = `'${text}`;
            }
            return `"${text.replaceAll('"', '""')}"`;
        };

        const series = to_array(option.series);
        let rows = [];
        if (series.length > 0 && series[0].type === 'pie') {
            rows.push([headers.name, headers.value]);
            to_array(series[0].data)
                // the half pie has a filler item to hide its lower half
                .filter((item) => !item.is_filler)
                .forEach((item) => rows.push([item.name, get_value(item)]));
        } else if (series.length > 0 && series[0].type === 'sunburst') {
            rows.push([headers.name, headers.value]);
            const add_nodes = (nodes, path) => {
                to_array(nodes).forEach((node) => {
                    const node_path = [...path, node.name];
                    rows.push([node_path.join(' > '), get_value(node)]);
                    add_nodes(node.children, node_path);
                });
            };
            add_nodes(series[0].data, []);
        } else {
            const category_axis = [...to_array(option.xAxis), ...to_array(option.yAxis)]
                .find((axis) => axis.type === 'category');
            const categories = to_array(category_axis?.data).map(get_value);
            const series_data = series.map((serie) => to_array(serie.data));
            rows.push([headers.name, ...series.map((serie) => serie.name || headers.value)]);
            rows = rows.concat(categories.map(
                (category, index) => [category, ...series_data.map((data) => get_value(data[index] ?? ''))]
            ));
        }

        return rows.map((row) => row.map(escape).join(delimiter)).join('\r\n');
    },

    /**
     * Download the data of a chart as a CSV file named after its card
     *
     * @param {Object} chart ECharts instance
     */
    exportChartToCsv: function (chart) {
        const option = chart.getOption();
        // getOption() returns the components as arrays
        const csv_options = option.toolbox[0].feature.myExportCsv;
        const csv = this.getChartCsv(option, csv_options.delimiter, csv_options.headers);
        const label = $(chart.getDom()).closest('.g-chart').find('.main-label').text().trim();

        const link = document.createElement('a');
        link.href = URL.createObjectURL(new Blob([`\ufeff${csv}`], {type: 'text/csv;charset=utf-8'}));
        link.download = `${(label || 'chart').replace(/[\\/:*?\x22<>|]/g, '_')}.csv`;
        link.click();
        setTimeout(() => URL.revokeObjectURL(link.href));
    }
};

/**
 * @typedef GLPIDashboardParams
 * @property {number} [cols] Number of columns
 * @property {number} [rows] Number of rows
 * @property {number} [cell_length] Length of a cell
 * @property {number} [cell_margin] Margin of a cell
 * @property {string} [rand] Random string to identify the dashboard instance
 * @property {boolean} [embed] Embed mode
 * @property {string|null} [token] Token
 * @property {number|null} [entities_id] Entities ID
 * @property {number|boolean|null} [is_recursive] Recursive
 * @property {number|null} [profiles_id] Profile ID of the user who shared the dashboard
 * @property {number|null} [users_id] User ID of the user who shared the dashboard
 * @property {{}[]} [all_cards] All cards
 * @property {string} [context] Dashboard context
 * @property {string} [current] Current dashboard
 * @property {boolean} [mini] Whether the dashboard is in mini mode (for ticket search page)
 * @property {number} [batches] Number of parallel streamed requests loading the cards of a whole dashboard (0: one request per card)
 */

class GLPIDashboard {
    /**
     * @param {GLPIDashboardParams|undefined} params
     */
    constructor(params) {
        this.grid = null;
        this.elem_id = "";
        this.element = null;
        this.elem_dom = null;
        this.rand = null;
        this.interval = null;
        this.current_name = null;
        this.markdown_editors = [];
        this.all_cards = [];
        this.all_widgets = [];
        this.edit_mode = false;
        this.filter_mode = false;
        this.embed = false;
        this.ajax_cards = false;
        this.batches = 0;
        this.context = "core";
        this.markdown_contents = [];
        this.dash_width = 0;
        this.cell_margin = 3;
        this.cols = 26;
        this.filters = "{}";
        this.filters_selector = "";
        this._filters_cache = {};
        this._filters_version = 0;

        GridStack.renderCB = (el, w) => {
            el.parentElement.innerHTML = w.content;
        };

        // get passed options and merge it with default ones
        let options = (typeof params !== 'undefined') ? params: {};
        /** @type {GLPIDashboardParams} */
        const default_options = {
            cols:        24,
            rows:        24,
            cell_length: 40,
            cell_margin: 5,
            rand:        '',
            embed:       false,
            token:       null,
            entities_id: null,
            is_recursive:null,
            profiles_id: null,
            users_id:    null,
            ajax_cards:  true,
            batches:     0,
            all_cards:   [],
            context:     "core"
        };
        options = Object.assign({}, default_options, options);

        this.rand         = parseInt(options.rand);
        this.elem_id      = "#dashboard-" + this.rand;
        this.element      = $(this.elem_id);
        this.elem_dom     = this.element[0];
        this.current_name = $(`${this.elem_id} .dashboard_select`).val() || options.current;
        this.embed        = options.embed;
        this.token        = options.token;
        this.entities_id  = options.entities_id;
        this.is_recursive = options.is_recursive;
        this.profiles_id  = options.profiles_id;
        this.users_id     = options.users_id;
        this.ajax_cards   = options.ajax_cards;
        this.batches      = parseInt(options.batches) || 0;
        this.all_cards    = options.all_cards;
        this.all_widgets  = options.all_widgets;
        this.context      = options.context;
        this.dash_width   = this.element.width();
        this.cell_margin  = options.cell_margin;
        this.cols         = options.cols;
        this.rows         = options.rows;
        this.filters_selector = this.elem_id + ' .filters';

        // The page carries the items and the filters of `options.current`, the browser may have restored another selection
        const is_page_dashboard = this.current_name === options.current;
        if (is_page_dashboard && options.filters !== undefined && options.filters !== null) {
            // Filters sent with the page (an empty set is serialized as an array)
            this._filters_cache[this.current_name] = Array.isArray(options.filters) ? {} : options.filters;
        }

        // compute the width offset of gridstack container relatively to viewport
        const elem_domRect = this.elem_dom.getBoundingClientRect();
        const width_offset = elem_domRect.left + (window.innerWidth - elem_domRect.right) + 0.02;

        const gridstack_options = {
            column: options.cols,
            maxRow: (options.rows + 1), // +1 for a hidden item at bottom (to fix height)
            margin : this.cell_margin,
            float: true, // widget can be placed anywhere on the grid, not only on top
            animate: false, // as we don't move widget automatically, we don't need animation
            draggable: { // override jquery ui draggable options
                'cancel': 'textarea', // avoid draggable on some child elements
                // GridStack auto-scrolls as long as the dragged card is clipped by the viewport, not when the cursor
                // nears an edge: dragging a card whose top is scrolled out scrolls the page up to the top.
                'scroll': false,
            },
            // columnOpts is intentionally NOT used: GridStack v12 triggers GridStackEngine._fixCollisions
            // during the column change, which causes infinite recursion (moveNode <-> _fixCollisions)
            // when float:true is enabled. Mobile layout is managed manually via this.switchColumnLayout().
        };
        this.grid = GridStack.init(gridstack_options, `#grid-stack-${options.rand}`);

        // ECharts keeps the size it had when it was initialized: resize the charts with their card
        // (browser zoom, window or sidebar resized, card resized in edit mode)
        this.cards_observer = new ResizeObserver((entries) => {
            entries.forEach((entry) => {
                entry.target.querySelectorAll('[_echarts_instance_]').forEach((chart_el) => {
                    window.echarts?.getInstanceByDom(chart_el)?.resize();
                });
            });
        });
        this.grid.on('added', (event, items) => {
            items.forEach((item) => {
                this.cards_observer.observe(item.el);
            });
        });
        this.grid.on('removed', (event, items) => {
            items.forEach((item) => {
                this.cards_observer.unobserve(item.el);
            });
        });

        // set grid in static to prevent edition (unless user click on edit button)
        // previously in option, but current version of gridstack has a bug with one column mode (responsive)
        // see https://github.com/gridstack/gridstack.js/issues/1229
        this.grid.setStatic(true);

        this.mobile_threshold = Math.round(768 - width_offset);

        // Apply mobile layout if needed on initial load
        window.requestAnimationFrame(() => {
            this.switchColumnLayout(options.cols);
            // the single column layout changes the ratios of the card numbers
            this.fitNumbers();
        });

        // set the width of the select box to match the selected option
        this.resizeSelect();

        // init filters from storage
        this.initFilters();
        if (is_page_dashboard) {
            // The grid items are rendered with the page, only their content is left to load
            this.loadCards();
        } else {
            this.refreshDashboard();
        }

        // animate the dashboards once all card are loaded (single ajax mode)
        if (!this.ajax_cards) {
            this.animateNumbers();
        }

        // change dashboard
        $(`${this.elem_id} .toolbar .dashboard_select`).change((e) => {
            const dropdown = $(e.currentTarget);
            this.current_name = dropdown.val();
            const selected_label = dropdown.find('option:selected').text();
            $(".dashboard-name").val(selected_label);
            this.refreshDashboard();
            this.setLastDashboard();
            this.initFilters();
        });

        // add dashboard
        $(`${this.elem_id} .toolbar .add-dashboard`).click(() => {
            this.addForm();
        });
        $(document).on('submit', '.display-add-dashboard-form', (e) => {
            e.preventDefault();

            glpi_close_all_dialogs();
            const button    = $(e.currentTarget);
            const form_data = {};
            $.each(button.closest('.display-add-dashboard-form').serializeArray(), function() {
                form_data[this.name] = this.value;
            });

            this.addNew(form_data);
        });

        // delete dashboard
        $(`${this.elem_id} .toolbar .delete-dashboard`).click(() => {
            this.delete();
        });

        //clone dashboard
        $(`${this.elem_id} .toolbar .clone-dashboard`).click(() => {
            this.clone();
        });

        // embed mode toggle
        $(`${this.elem_id} .toolbar .open-embed`).click(() => {
            glpi_ajax_dialog({
                title: __("Share or embed this dashboard"),
                url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
                params: {
                    action:  'display_embed_form',
                    dashboard: this.current_name
                },
            });
        });

        // edit mode toggle
        $(`${this.elem_id} .toolbar .edit-dashboard`).click((e) => {
            const activate = !$(e.currentTarget).hasClass('active');

            this.setEditMode(activate);
            this.setFilterMode(activate);
        });

        // filter mode toggle
        $(`${this.elem_id} .toolbar .filter-dashboard`).on('click', (e) => {
            const activate = !$(e.currentTarget).hasClass('active');

            this.setFilterMode(activate);
        });

        // fullscreen mode toggle
        $(`${this.elem_id} .toggle-fullscreen`).click((e) => {
            this.toggleFullscreenMode($(e.currentTarget));
        });
        // trigger fullscreen off (by esc key)
        $(document).on('fullscreenchange webkitfullscreenchange mozfullscreenchange MSFullscreenChange', () => {
            if (!document.webkitIsFullScreen
                && !document.mozFullScreen
                && !document.msFullscreenElement) {
                this.removeFullscreenModeClass();
            }
        });

        // night mode toggle
        $(`${this.elem_id} .toolbar .night-mode`).click((e) => {
            $(e.currentTarget).toggleClass('active');
            this.element.toggleClass('theme-dark');
        });

        // refresh mode toggle
        $(`${this.elem_id} .toolbar .auto-refresh`).click((e) => {
            const target = $(e.currentTarget);
            target.toggleClass('active');
            const active = target.hasClass('active');

            if (active) {
                let minutes = parseInt(CFG_GLPI.refresh_views);
                if (minutes === 0 || Number.isNaN(minutes)) {
                    minutes = 30;
                }
                const seconds = minutes * 60;
                this.interval = setInterval(() => {
                    this.refreshDashboard();
                }, seconds * 1000);
            } else {
                clearInterval(this.interval);
            }
        });

        // browser resized (use debounce to delay generation of css)
        let debounce;
        $(window).on('resize', (event) => {
            if (event.target !== window) {
                return;
            }

            window.clearTimeout(debounce);
            debounce = window.setTimeout(() => {
                this.switchColumnLayout(this.cols);

                // fit again numbers, for the new width of the dashboard
                this.dash_width = this.element.width();
                this.fitNumbers();
            }, 200);
        });

        // publish rights
        $(document).on('click', '.display-rights-form .save_rights', (e) => {
            glpi_close_all_dialogs();

            const button    = $(e.target);
            const form_data = {};
            $.each(button.closest('.display-rights-form').serializeArray(), (i, v) => {
                const current_val = v.value.split('-');
                if (current_val.length !== 2) {
                    return;
                }
                const right_name  = current_val[0];
                const value       = current_val[1];
                if (!(right_name in form_data)) {
                    form_data[right_name] = [];
                }
                form_data[right_name].push(value);
            });
            const is_private = button.closest('.display-rights-form').find('select[name="is_private"]').val();

            $.post({
                url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
                data: {
                    action:     'save_rights',
                    dashboard:  this.current_name,
                    rights:     form_data,
                    is_private: is_private,
                }
            });
        });

        // event: moving item
        this.grid.on('dragstop', () => {
            this.saveDashboard();
        });

        // event: resize item
        this.grid.on('resizestop', (event, elem) => {
            this.saveDashboard();

            // animate the number
            this.animateNumbers($(elem));
        });


        $(this.elem_id).on('click', '.delete-item', (e) => {
            // delete item
            const item = $(e.target).closest('.grid-stack-item').get(0);
            this.grid.removeWidget(item);
            this.saveDashboard();
        }).on('click', '.refresh-item', (e) => {
            // refresh item
            const refresh_ctrl = $(e.target);
            const item = refresh_ctrl.closest('.grid-stack-item');
            const id = item.attr('gs-id');

            this.getCardsAjax(`[gs-id="${CSS.escape(id)}"]`);
        }).on('click', '.edit-item', (e) => {
            // edit item
            const edit_ctrl = $(e.target);
            const item      = edit_ctrl.parent().parent('.grid-stack-item');
            const card_opt  = item.data('card-options');

            glpi_ajax_dialog({
                title: __("Edit this card"),
                url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
                params: {
                    action:       'display_edit_widget',
                    dashboard:    this.current_name,
                    gridstack_id: item.attr('gs-id'),
                    card_id:      card_opt.card_id,
                    x:            item.attr('gs-x') ?? 0,
                    y:            item.attr('gs-y') ?? 0,
                    width:        item.attr('gs-w') ?? 1,
                    height:       item.attr('gs-h') ?? 1,
                    card_options: card_opt,
                },
                modalclass: 'modal-lg',
            });
        }).on("click", '.cell-add', (e) => {
            // add new widget form
            const add_ctrl = $(e.target);

            glpi_ajax_dialog({
                title: __("Add a card"),
                url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
                params: {
                    action: 'display_add_widget',
                    dashboard: this.current_name,
                    x: add_ctrl.data('x'),
                    y: add_ctrl.data('y')
                },
                modalclass: 'modal-lg',
            });
        }).on("click", '.filters_toolbar .add-filter', () => {
            // add new filter
            glpi_close_all_dialogs();

            const filters = this.getFiltersFromDB();
            const filter_names    = Object.keys(filters);

            glpi_ajax_dialog({
                title: __("Add a filter"),
                url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
                params: {
                    action: 'display_add_filter',
                    dashboard: this.current_name,
                    used: filter_names
                },
            });
        }).on("click", '.filters_toolbar .delete-filter', (e) => {
            // delete existing filter
            const filter = $(e.target).closest('.filter');
            const filter_id = filter.data('filter-id');

            // remove filter from dom
            filter.remove();

            // remove filter from storage and refresh cards
            const filters = this.getFiltersFromDB();
            delete filters[filter_id];
            this.setFiltersInDB(filters);
            this.refreshCardsImpactedByFilter(filter_id, filters);
        });

        // save new or existing widget (submit form)
        $(document).on('submit', '.display-widget-form ', (event) => {
            event.preventDefault();

            this.setWidgetFromForm($(event.target));
        });

        // save new filter (submit form)
        $(document).on('submit', '.display-filter-form ', (event) => {
            event.preventDefault();

            const form = $(event.target);

            this.setFilterFromForm(form);
        });

        // rename dashboard
        $(document).on('click', '.save-dashboard-name ', (event) => {
            event.preventDefault();
            // change in selector
            $('.dashboard_select option[value="' + CSS.escape(this.current_name) + '"]')
                .text($(".dashboard-name").val());
            this.saveDashboard();

            $('.display-message')
                .addClass('success')
                .text(_.unescape(__("Saved")))
                .show('fade').delay(2000).hide('fade');
        });

        // reset dashboard
        $(document).on('click', 'button.reset-dashboard ', (event) => {
            event.preventDefault();
            this.resetDashboard();
        });
        $(document).on('click', 'button[name="confirm-reset-dashboard"]', (event) => {
            event.preventDefault();
            const btn = $(event.target);
            const selected_dashboard = btn
                .closest('.dashboard-reset-container')
                .find('select[name="default_dashboard_key"]');
            $.ajax({
                url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
                method: 'POST',
                data: {
                    action: 'reset',
                    dashboard: this.current_name,
                    default_dashboard_key: selected_dashboard.val(),
                }
            }).then(() => {
                glpi_toast_info(__('Dashboard has been reset to default'));
                if (window.reloadTab !== undefined) {
                    window.glpi_close_all_dialogs();
                    window.reloadTab();
                } else {
                    this.initFilters();
                    this.refreshDashboard();
                    window.glpi_close_all_dialogs();
                }
            }, () => {
                glpi_toast_error(__('An error occurred while resetting the dashboard'));
                glpi_close_all_dialogs();
            });
        });

        // display widget types after selecting a card
        $(document).on('select2:select', '.display-widget-form select[name=card_id]', (event) => {
            const select2_data      = event.params.data;
            const selected          = select2_data.id;
            const widgettype_field  = $(event.target).closest('.display-widget-form').find('.widgettype_field');
            const available_widgets = this.all_cards[selected].widgettype;
            const force_checked     = available_widgets.length === 1;

            widgettype_field
                .show()
                .find('input[type=radio]')
                .next('label').css('display', 'none').end()
                .filter(available_widgets.map((value) => `[value="${CSS.escape(value)}"]`).join(','))
                .prop("checked", force_checked)
                .trigger('change')
                .next('label').css('display', 'inline-block');
        });

        // display gradient and limit after selecting a widget
        $(document).on('change', '.display-widget-form [name=widgettype]', (e) => {
            const widgetdom   = $(e.target);
            const widgettype  = widgetdom.val();
            const widget      = this.all_widgets[widgettype];
            const usegradient = widget.gradient || false;
            const pointlabels = widget.pointlbl || false;
            const uselimit    = widget.limit || false;
            const width       = widget.width  || 2;
            const height      = widget.height || 2;

            const form = widgetdom.closest('.display-widget-form');
            form.find('.gradient_field').toggle(usegradient);
            form.find('.pointlbl_field').toggle(pointlabels);
            form.find('.limit_field').toggle(uselimit);

            const width_field = form.find('[name="width"]');
            const height_field = form.find('[name="height"]');
            if (width_field.val() == 0) {
                width_field.val(width);
            }
            if (height_field.val() == 0) {
                height_field.val(height);
            }
        });

        // markdown textarea edited
        $(document).on('input', '.card.markdown textarea.markdown_content', (e) => {
            this.saveMarkdown($(e.target));
        });

        // ratios of the card numbers for the dashboard width
        this.fitNumbers();

        // Keep track of instance
        window.GLPI.Dashboard.dashboards[this.rand] = this;
    }

    /**
     * Save the textarea content to the markdown_contents array and mark the grid-stack-item as dirty (needing saved)
     * @param {jQuery} textarea jQuery textarea element
     */
    saveMarkdown(textarea) {
        const item = textarea.closest('.grid-stack-item');
        const content = textarea.val();
        const gs_id = item.attr('gs-id');

        item.addClass('dirty');
        this.markdown_contents[gs_id] = content;
    }

    /**
     * @param {jQuery} form
     * @return {boolean}
     */
    setWidgetFromForm(form) {
        glpi_close_all_dialogs();
        const form_data  = {};

        $.each(form.serializeArray(), function() {
            form_data[this.name] = this.value;
        });

        // no card selected
        if (form_data.card_id === "0") {
            return false;
        }

        form_data.card_options = form_data.card_options || {};
        if (typeof form_data.card_options === "string") {
            form_data.card_options = JSON.parse(form_data.card_options);
        }

        const edit_item = "old_id" in form_data && form_data.old_id.length > 0;

        // prepare options
        form_data.card_options.color        = form_data.color || null;
        form_data.card_options.widgettype   = form_data.widgettype || null;
        form_data.card_options.palette      = form_data.palette || null;
        form_data.card_options.use_gradient = form_data.use_gradient || 0;
        form_data.card_options.point_labels = form_data.point_labels || 0;
        form_data.card_options.legend       = form_data.legend || 0;
        form_data.card_options.limit        = form_data.limit || 7;

        // specific case for markdown
        if (
            form_data.card_id === "markdown_editable"
            && !('markdown_content' in form_data.card_options)
        ) {
            form_data.card_options.markdown_content = "";
        }

        // id edit mode remove old item before adding the new
        if (edit_item === true) {
            if (form_data.old_id === "0") {
                return false;
            }
            const item = $('.grid-stack-item[gs-id="' + CSS.escape(form_data.old_id) + '"]')[0];
            this.grid.removeWidget(item);
        }

        // complete ajax data
        const uuid = getUuidV4();
        form_data.gridstack_id = form_data.card_id+"_"+uuid;
        form_data.card_options.card_id = form_data.card_id;
        form_data.card_options.gridstack_id = form_data.gridstack_id;

        const args = form_data.card_options;
        args.apply_filters = this.getFiltersFromDB();

        // add the new widget
        const widget = this.addWidget(form_data);

        // get the html of the new card and save dashboard
        $.get({
            url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
            data: {
                action:    'get_card',
                dashboard: this.current_name,
                card_id:   form_data.card_id,
                args:      args,
            }
        }).then((card_html) => {
            widget
                .children('.grid-stack-item-content')
                .append(card_html);
            this.animateNumbers(widget);
            this.saveDashboard();
        });
    }

    addWidget(p) {
        const gridstack_id = p.gridstack_id;
        const x            = parseInt(p.x || -1);
        const y            = parseInt(p.y || -1);
        const width        = parseInt(p.width || 2);
        const height       = parseInt(p.height || 2);
        const options      = p.card_options || {};

        const html = `
            <span class="controls">
                <i class="refresh-item ti ti-refresh" title="${__("Refresh this card")}"></i>
                <i class="edit-item ti ti-edit" title="${__("Edit this card")}"></i>
                <i class="delete-item ti ti-x" title="${__("Delete this card")}"></i>
            </span>
            <div class="grid-stack-item-content"></div>`;

        // add the widget to the grid
        const widget = this.grid.addWidget({
            'x': x,
            'y': y,
            'w': width,
            'h': height,
            'autoPosition': x < 0 || y < 0,
            'id': gridstack_id,
            'content': html
        });

        // append options
        $(widget).attr('data-card-options', JSON.stringify(options));

        return $(widget);
    }

    setFilterFromForm(form) {
        glpi_close_all_dialogs();
        const form_data  = {};

        $.each(form.serializeArray(), function() {
            form_data[this.name] = this.value;
        });

        // get the html of the new card and save dashboard
        $.get({
            url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
            data: {
                action:    'get_filter',
                filter_id: form_data.filter_id,
            }
        }).then((filter_html) => {
            $(this.filters_selector).append(filter_html);
            this.saveFilter(form_data.filter_id, []);
        });
    }

    refreshDashboard() {
        const gridstack = $(this.elem_id+" .grid-stack");
        document.querySelectorAll('div[_echarts_instance_]').forEach((el) => {
            window.echarts.getInstanceByDom(el)?.dispose();
        });
        this.grid.removeAll();

        const data = {
            dashboard: this.current_name,
            action: 'get_dashboard_items',
            cols: this.cols,
            rows: this.rows,
        };
        if (this.embed) {
            data.embed        = 1;
            data.token        = this.token;
            data.entities_id  = this.entities_id;
            data.is_recursive = this.is_recursive;
            data.profiles_id  = this.profiles_id;
            data.users_id     = this.users_id;
        }

        $.get({
            url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
            data: data
        }).then((html) => {
            gridstack.prepend(html);
            gridstack.find('.grid-stack-item').each((i, elem) => {
                this.grid.makeWidget(elem);
            });
            this.loadCards();
        });
    }

    /**
     * Load the content of the cards present in the grid
     */
    loadCards() {
        this.getCardsAjax();

        const is_placeholder = CFG_GLPI['is_demo_dashboards'] === "1";
        if (is_placeholder) {
            // Hide filters toolbar and show the placeholder info
            $(this.elem_id).find('.filters_toolbar').addClass('d-none');
            $(this.elem_id).find('.placeholder_info').removeClass('d-none');
        } else {
            // Hide the placeholder info and show filters toolbar
            $(this.elem_id).find('.placeholder_info').addClass('d-none');
            $(this.elem_id).find('.filters_toolbar').removeClass('d-none');
        }
    }

    setLastDashboard() {
        $.post({
            url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
            data: {
                dashboard: this.current_name,
                page: (location.origin+location.pathname)
                    .replace(CFG_GLPI.url_base, ''),
                action: 'set_last_dashboard',
            }
        });
    }

    saveFilter(filter_id, value) {
        // store current filter in localStorage
        const filters = this.getFiltersFromDB();
        if (JSON.stringify(filters[filter_id] ?? null) === JSON.stringify(value ?? null)) {
            // Filters call this when they are initialized: nothing to save, no card to refresh
            return;
        }
        filters[filter_id] = value;

        // persist (async, no need to wait: the refresh below carries the filters)
        this.setFiltersInDB(filters);

        // refresh sortable
        sortable(this.filters_selector, 'reload');

        // we directly apply the filters we already have in memory. no more re-reading from the server, no more waiting
        this.refreshCardsImpactedByFilter(filter_id, filters);
    }

    refreshCardsImpactedByFilter(filter_id, filters) {
        // One call for all the impacted cards, so that they are requested together
        this.getCardsAjax(`:has(.card.filter-${CSS.escape(filter_id)})`, filters);
    }

    saveDashboard(force_refresh) {
        force_refresh = force_refresh | false;

        const serializedData = $.makeArray(
            this.element.find('.grid-stack-item:visible:not(.grid-stack-placeholder)')
        ) .map((v) => {
            const gs_id = $(v).attr('gs-id');
            const options = $(v).data('card-options');

            // replace markdown content (this to avoid unwanted slashing)
            if (_.keys(this.markdown_contents).length > 0
                && gs_id in this.markdown_contents) {
                options.markdown_content = this.markdown_contents[gs_id];
            }

            return gs_id ? {
                gridstack_id: $(v).attr('gs-id'),
                card_id: options.card_id,
                x: $(v).attr('gs-x') ?? 0,
                y: $(v).attr('gs-y') ?? 0,
                width: $(v).attr('gs-w') ?? 1,
                height: $(v).attr('gs-h') ?? 1,
                card_options: options
            } : null;
        });

        $.post({
            url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
            data: {
                action: 'save_items',
                dashboard: this.current_name,
                items: serializedData,
                title: $(".dashboard-name").val()
            }
        }).then(() => {
            if (force_refresh) {
                this.refreshDashboard();
            }
        });
    }

    resetDashboard() {
        glpi_ajax_dialog({
            title: __("Reset to default"),
            url: `${CFG_GLPI.root_doc}/ajax/dashboard.php`,
            params: {
                action: 'prepare_reset',
                dashboard: this.current_name,
            }
        });
    }

    /**
     * Switch between single-column (mobile) and multi-column (desktop) layout depending on the
     * current grid container width vs the mobile threshold.
     *
     * GridStack v12 columnOpts triggers GridStackEngine._fixCollisions during column changes.
     * With float:true enabled, this causes infinite recursion (moveNode <-> _fixCollisions).
     * To prevent this, float is temporarily disabled during the column switch (pushing items
     * down deterministically terminates), then restored afterwards.
     *
     * @param {number} desktop_cols - the original number of columns to restore on desktop
     */
    switchColumnLayout(desktop_cols) {
        if (typeof this.grid?.getColumn !== 'function') {
            return;
        }

        const grid_width = (this.grid.el?.clientWidth) || this.elem_dom.clientWidth;
        const is_mobile  = grid_width > 0 && grid_width <= this.mobile_threshold;
        const current    = this.grid.getColumn();

        if (is_mobile && current !== 1) {
            this.grid.float(false);
            this.grid.column(1, 'compact');
            this.grid.float(true);
            this.grid.cellHeight(60, false);
        } else if (!is_mobile && current === 1) {
            this.grid.float(false);
            this.grid.column(desktop_cols, 'moveScale');
            this.grid.float(true);
            this.grid.cellHeight('auto', false);
        }
    }

    /**
     * Card numbers and labels are sized in CSS from their card (see dashboard.scss). Narrow dashboards, and the
     * single column layout, use larger ratios, set here through `--dashboard-text-offset`.
     */
    fitNumbers() {
        const text_offset = (this.dash_width <= 700 || $(this.grid?.el).hasClass('gs-1')) ? '1.8' : '1.16';
        if (this.text_offset !== text_offset) {
            this.text_offset = text_offset;
            this.element.css('--dashboard-text-offset', text_offset);
        }
    }

    animateNumbers(parent_item) {
        parent_item = parent_item || $('body');

        parent_item
            .find('.multiple-numbers, .summary-numbers, .big-number')
            .find('.formatted-number')
            .each(function () {
                const count        = $(this);
                const precision    = count.data('precision');
                const number       = count.children('.number');
                const targetNumber = number.text();

                // Some custom formats may contain text in the number field, no animation in this case
                if (isNaN(number.text())) {
                    return true;
                }

                jQuery({ Counter: 0 }).animate({ Counter: number.text() }, {
                    duration: 800,
                    easing: 'swing',
                    step: function () {
                        number.text(this.Counter.toFixed(precision));
                    },
                    complete: function () {
                        number.text(targetNumber);
                    }
                });
            });
    }

    setEditMode(activate) {
        this.edit_mode = typeof activate == "undefined" ? true : activate;

        const edit_ctrl = $(this.elem_id+" .toolbar .edit-dashboard");
        edit_ctrl.toggleClass('active', activate);
        this.element.toggleClass('edit-mode', activate);
        this.grid.setStatic(!activate);

        // set filters as sortable (draggable) or not
        if ($(this.filters_selector).children().length > 0) {
            sortable(this.filters_selector, activate ? 'enable' : 'disable');
        }

        if (!this.edit_mode) {
            // save markdown textareas set as dirty
            const dirty_textareas = $(".grid-stack-item.dirty");
            if (dirty_textareas.length > 0) {
                this.saveDashboard(true);
            }
        }
    }

    setFilterMode(activate) {
        this.filter_mode = typeof activate == "undefined" ? true : activate;

        const edit_ctrl = $(this.elem_id+" .toolbar .filter-dashboard");
        edit_ctrl.toggleClass('active', activate);
        this.element.toggleClass('filter-mode', activate);

        // set filters as sortable (draggable) or not
        sortable('.filters', activate ? 'enable' : 'disable');
    }

    toggleFullscreenMode(fs_ctrl) {
        const fs_enabled = !fs_ctrl.hasClass('active');

        this.element.toggleClass('fullscreen');
        fs_ctrl.toggleClass('active');

        // desactivate edit mode
        if (fs_enabled) {
            this.setEditMode(false);
        }

        // fullscreen browser api
        if (fs_enabled) {
            GoInFullscreen(this.elem_dom);
        } else {
            GoOutFullscreen();
        }
    }

    removeFullscreenModeClass() {
        this.element
            .removeClass('fullscreen')
            .find('.toggle-fullscreen').removeClass('active');
    }

    /**
     * Clone current dashboard
     * (clean all previous gridstack_id in cards)
     */
    clone() {
        $.post({
            url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
            data: {
                dashboard: this.current_name,
                action: 'clone_dashboard',
            },
            dataType: 'json'
        }).then((new_dash) => {
            this.addNewDashbardInSelect(new_dash.title, new_dash.key);
        });
    }

    /**
     * Delete current dashboard
     */
    delete() {
        const confirm_msg = __("Are you sure you want to delete the dashboard %s?")
            .replace('%s', this.current_name);
        if (window.confirm(confirm_msg, __("Delete this dashboard"))) {
            $.post({
                url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
                data: {
                    action: 'delete_dashboard',
                    dashboard: this.current_name,
                }
            }).then(() => {
                $(this.elem_id + " .toolbar .dashboard_select")
                    .find(`option[value="${CSS.escape(this.current_name)}"]`).remove()
                    .end() // reset find filtering
                    .prop("selectedIndex", 0)
                    .trigger('change');
            });
        }
    }

    /**
     * Display form to add a new dashboard
     */
    addForm() {
        glpi_ajax_dialog({
            title: __("Add a dashboard"),
            url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
            params: {
                action: 'add_new',
            }
        });
    }

    addNew(form_data) {
        $.post({
            url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
            data: {
                action: 'save_new_dashboard',
                title: form_data.title,
                context: this.context,
            }
        }).then((dashboard_key) => {
            this.addNewDashbardInSelect(form_data.title, dashboard_key);
            this.setEditMode(true);
        });
    }

    /**
     * Add a option to top left dashboard select
     */
    addNewDashbardInSelect(label, value) {
        const newOption = new Option(label, value, false, true);
        $(this.elem_id + " .toolbar .dashboard_select")
            .append(newOption)
            .trigger('change');
    }

    /**
     * Load the content of the cards, all of them or the ones matching a selector
     *
     * @param {string} [specific_one] Selector added to the grid items one, to load only some cards
     * @param {Object} [filters] Filters to apply, the saved ones by default
     * @param {boolean} [batches=true] Whether several cards may share a request
     * @return {Promise[]}
     */
    getCardsAjax(specific_one, filters, batches = true) {
        specific_one = specific_one || "";

        // Callers that already know the filters can pass them in to avoid a redundant synch round-trip to the server
        filters = filters || this.getFiltersFromDB();

        const requested_cards = [];
        const card_ajax_data = [];
        $(this.elem_dom).find(".grid-stack-item:not(.lock-bottom)"+specific_one).each((i, card) => {
            card         = $(card);
            const card_opt     = card.data('card-options');
            const gridstack_id = card.attr('gs-id');
            const card_id      = card_opt.card_id || card.attr('gs-id');

            card_opt.gridstack_id = gridstack_id;

            // store markdown after card reload
            if ("markdown_content" in card_opt) {
                this.markdown_contents[gridstack_id] = card_opt.markdown_content;
            }

            // append filters
            card_opt.apply_filters = filters;

            const card_data = {
                'card_id': card_id,
                'args': card_opt,
            };
            card_ajax_data.push(card_data);
            requested_cards.push({
                'card_el': card,
                ...card_data,
            });
        });

        if (this.ajax_cards) {
            // The page sent requests for its cards while its scripts were loading: the first load of the whole grid reads them, once
            const early = specific_one.length === 0 ? window.glpi_dashboard_early_cards?.[this.rand] : undefined;
            if (early !== undefined) {
                delete window.glpi_dashboard_early_cards[this.rand];
            }

            if (batches && !this.embed && this.batches > 0 && (requested_cards.length > 1 || early !== undefined)) {
                // Several cards: a few parallel requests, each one streaming its cards as they are computed
                if (early === undefined) {
                    return this.splitCardsInBatches(requested_cards).map((batch) => this.loadCardsBatch(batch));
                }

                const by_id   = new Map(requested_cards.map((card) => [card.args.gridstack_id, card]));
                const covered = new Set();
                const started = early.map((batch) => {
                    // Another dashboard may hold items with the same ids: only the dashboard the page asked for can use them
                    const cards = batch.dashboard === this.current_name
                        ? batch.ids.map((id) => by_id.get(id)).filter((card) => card !== undefined)
                        : [];
                    if (cards.length === 0) {
                        // Requests sent for a dashboard that is no longer the displayed one
                        batch.response.then((response) => response.body?.cancel(), () => {});
                        return Promise.resolve();
                    }
                    cards.forEach((card) => covered.add(card.args.gridstack_id));
                    return this.loadCardsBatch(cards, batch.response);
                });
                const others = requested_cards.filter((card) => !covered.has(card.args.gridstack_id));

                return [
                    ...started,
                    ...(others.length > 0 ? this.splitCardsInBatches(others).map((batch) => this.loadCardsBatch(batch)) : []),
                ];
            }

            // Multi ajax mode, spawn a request for each card
            const promises = [];
            requested_cards.forEach((requested_card) => {
                const card = requested_card.card_el;

                const data = {
                    'action':      'get_card',
                    'dashboard':   this.current_name,
                    'card_id':     requested_card.card_id,
                    'args':        requested_card.args,
                };
                if (this.embed) {
                    data.embed        = 1;
                    data.token        = this.token;
                    data.entities_id  = this.entities_id;
                    data.is_recursive = this.is_recursive;
                    data.profiles_id  = this.profiles_id;
                    data.users_id     = this.users_id;
                }

                promises.push($.get(CFG_GLPI.root_doc+"/ajax/dashboard.php", data).then((html) => {
                    card.children('.grid-stack-item-content').html(html);

                    this.animateNumbers(card);
                }, () => {
                    card.html("<div class='empty-card card-error'><i class='ti ti-alert-triangle' aria-hidden='true'></i></div>");
                }));
            });

            return promises;
        } else {
            // Single ajax mode, spawn a single request
            const data = {
                'dashboard': this.current_name,
                'cards': card_ajax_data,
                'action': 'get_cards'
            };
            if (this.embed) {
                data.embed        = 1;
                data.token        = this.token;
                data.entities_id  = this.entities_id;
                data.is_recursive = this.is_recursive;
                data.profiles_id  = this.profiles_id;
                data.users_id     = this.users_id;
            }

            return $.ajax({
                url:CFG_GLPI.root_doc+"/ajax/dashboard.php",
                method: 'POST',
                data: data
            }).then((results) => {
                $.each(requested_cards, (i2, crd) => {
                    let has_result = false;
                    const card = crd.card_el;
                    $.each(results, (card_id, card_result) => {
                        if (crd.card_id === card_id) {
                            const html = card_result;
                            has_result = true;
                            card.children('.grid-stack-item-content').html(html);

                            this.animateNumbers(card);
                        }
                    });
                    if (!has_result) {
                        card.html("<div class='empty-card card-error'><i class='ti ti-alert-triangle' aria-hidden='true'></i></div>");
                    }
                });
            }, () => {
                $.each(requested_cards, (i2, crd) => {
                    const card = crd.card_el;
                    card.html("<div class='empty-card card-error'><i class='ti ti-alert-triangle' aria-hidden='true'></i></div>");
                });
            });
        }
    }

    /**
     * Split the cards into the groups loaded by one request each, number widgets (cheap) first in every group
     *
     * @param {{card_el: jQuery, card_id: string, args: Object}[]} cards
     * @return {Array[]}
     */
    splitCardsInBatches(cards) {
        const is_number = (card) => ['bigNumber', 'summaryNumbers', 'multipleNumber'].includes(card.args.widgettype);
        const sorted    = [...cards.filter(is_number), ...cards.filter((card) => !is_number(card))];
        const batches   = Array.from({length: Math.min(Math.max(this.batches, 1), sorted.length)}, () => []);
        sorted.forEach((card, i) => batches[i % batches.length].push(card));

        return batches;
    }

    /**
     * Load a group of cards with a single request, each card is displayed as soon as the server sends it
     *
     * @param {{card_el: jQuery, card_id: string, args: Object}[]} cards
     * @param {Promise<Response>} [started] Request already sent for these cards
     * @return {Promise<void>}
     */
    async loadCardsBatch(cards, started) {
        const pending = new Map(cards.map((card) => [card.args.gridstack_id, card.card_el]));
        // The cards are computed for this dashboard and its filters, which may change before the server sends them
        const dashboard  = this.current_name;
        const filters    = this._filters_version;
        const is_current = () => this.current_name === dashboard && this._filters_version === filters;
        // A later batch asking for the same card takes it over: this one no longer displays it nor requests it again
        const batch    = Symbol('cards batch');
        const is_owner = (card) => card.data('cards-batch') === batch;
        cards.forEach((card) => card.card_el.data('cards-batch', batch));
        const display = (line) => {
            if (line.trim() === '') {
                return;
            }
            try {
                const result = JSON.parse(line);
                const card   = pending.get(result.id);
                if (card === undefined || typeof result.html !== 'string') {
                    return;
                }
                if (!is_owner(card)) {
                    pending.delete(result.id);
                    return;
                }
                if (!is_current()) {
                    return;
                }
                pending.delete(result.id);

                card.children('.grid-stack-item-content').html(result.html);

                this.animateNumbers(card);
            } catch (e) {
                // An unreadable line or a card failing to render must not stop the next ones
                console.error(e);
            }
        };

        try {
            const response = await (started ?? fetch(`${CFG_GLPI.root_doc}/Dashboard/Cards`, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({
                    dashboard: this.current_name,
                    cards: cards.map((card) => ({
                        gridstack_id: card.args.gridstack_id,
                        card_id: card.card_id,
                        args: card.args,
                    })),
                }),
            }));
            if (!response.ok) {
                // The error page is not read: release the connection
                response.body?.cancel();
                throw new Error(`Unable to load the dashboard cards (HTTP ${response.status})`);
            }

            // One JSON object per line: a chunk may hold several lines or end in the middle of one
            const reader  = response.body.getReader();
            const decoder = new TextDecoder();
            let buffer = '';
            let ended  = false;
            while (!ended) {
                const {done, value} = await reader.read();
                ended   = done;
                buffer += decoder.decode(value, {stream: !done});
                const lines = buffer.split('\n');
                // The last piece is an unfinished line until the stream ends
                buffer = ended ? '' : lines.pop();
                lines.forEach(display);
            }
        } catch (e) {
            console.error(e);
        }

        if (this.current_name !== dashboard) {
            // Another dashboard was selected meanwhile: these cards are gone
            return;
        }

        // Cards not displayed (failed request, truncated response, card the server could not render, filters changed meanwhile) get their own request
        const missing = [...pending].filter(([, card]) => is_owner(card)).map(([id]) => id);
        await Promise.allSettled(missing.flatMap((id) => this.getCardsAjax(`[gs-id="${CSS.escape(id)}"]`, undefined, false)));
    }

    /**
     * init filters of the dashboard
     */
    initFilters() {
        if ($(this.filters_selector).length === 0) {
            return;
        }

        // copy: avoid mutating the cached filters used by later ajax calls
        const filters = { ...this.getFiltersFromDB() };

        // replace empty array by empty string to avoid jquery remove the corresponding key
        // when sending ajax query
        $.each(filters, ( index, value ) => {
            if (Array.isArray(value) && value.length === 0) {
                filters[index] = "";
            }
        });

        // get html of provided filters
        $.get({
            url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
            data: {
                "action": "get_dashboard_filters",
                "filters": filters,
                "dashboard": this.current_name,
            }
        }).then((html) => {
            $(this.filters_selector).html(html);
            // we must  emit an event to all filters to say them dashboard is ready
            $(document).trigger("glpiDasbhoardInitFilter");

            // start sortable on filter but disable it by default,
            // we will enable it when edit mode will be toggled on
            sortable(this.filters_selector, {
                placeholderClass: 'filter-placeholder',
                orientation: 'horizontal',
            })[0].addEventListener('sortupdate', (e) => {
                // after drag, save the order of filters in storage
                const items_after = $(e.detail.destination.items).filter(this.filters_selector);
                const filters     = this.getFiltersFromDB();
                const new_filters = {};
                $.each(items_after, (ia) => {
                    const filter_id = $(ia).data('filter-id');
                    new_filters[filter_id] = filters[filter_id];
                });

                this.setFiltersInDB(new_filters);
            });
            sortable(this.filters_selector, 'disable');
        });
    }

    /**
     * Return saved filter from server side database
     */
    getFiltersFromDB() {
        if (this.embed) {
            // Embed dashboards are displayed inside an anonymous context,
            // there is actually no stored filter data to fetch.
            return [];
        }

        // Avoid a synchronous round trip to the server on every call, several of which
        // happen on a single dashboard load (init, refresh, filter changes...).
        // Cache is keyed by dashboard, as the user can switch dashboards without a page reload.
        if (this._filters_cache[this.current_name] !== undefined) {
            return this._filters_cache[this.current_name];
        }

        let filters;
        $.ajax({
            method: 'GET',
            url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
            async: false,
            data: {
                action:    'get_filter_data',
                dashboard: this.current_name,
            },
            success: function(response) {
                filters = response;
            }
        });

        this._filters_cache[this.current_name] = filters || {};

        return this._filters_cache[this.current_name];
    }

    /**
     * Save an object of filters for the current dashboard into serverside database
     *
     * @param {Object} sub_filters
     */
    setFiltersInDB(sub_filters) {
        const filters = [];
        if (this.current_name.length > 0) {
            filters[this.current_name] = sub_filters;
        }

        this._filters_cache[this.current_name] = sub_filters;
        this._filters_version++;

        return $.ajax({
            method: 'POST',
            url: CFG_GLPI.root_doc+"/ajax/dashboard.php",
            data: {
                action:    'save_filter_data',
                dashboard: this.current_name,
                filters:   JSON.stringify(filters[this.current_name], (k, v) => {
                    return v === undefined ? null : v;
                }),
            }
        });
    }

    /**
     * Set the width of the select box to match the selected option
     */
    resizeSelect() {
        const select = document.querySelector(`${this.elem_id} .dashboard_select`);

        // mini dashboard doesn't have any filter/select
        if (select === null) {
            return;
        }

        select.addEventListener('change', (event) => {
            if (event.target.selectedIndex < 0) {
                return;
            }
            const tempSelect = document.createElement('select');
            const tempOption = document.createElement('option');
            tempOption.textContent = event.target.options[event.target.selectedIndex].text;
            tempSelect.style.cssText += `
              visibility: hidden;
              position: fixed;
           `;
            tempSelect.appendChild(tempOption);
            event.target.after(tempSelect);

            const tempSelectWidth = tempSelect.getBoundingClientRect().width;
            event.target.style.width = `${tempSelectWidth}px`;
            tempSelect.remove();
        });

        select.dispatchEvent(new Event('change'));
    }
}
window.GLPI.Dashboard.GLPIDashboard = GLPIDashboard;
// Legacy reference
window.GLPIDashboard = GLPIDashboard;
export default GLPIDashboard;
export {GLPIDashboard};
