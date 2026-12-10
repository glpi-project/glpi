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

/* global echarts, _ */

import '/js/modules/Dashboard/Dashboard.js';

/**
 * Renders the ECharts charts of the dashboard widgets (see Glpi\Dashboard\Widget).
 *
 * Each chart container holds its settings, as JSON, in its `data-glpi-chart` attribute:
 * - type: pie, sunburst, bar or line
 * - options: ECharts options
 * - and some type specific settings (see the init functions below)
 *
 * Containers already in the page are rendered when the module is loaded,
 * the ones added later (dashboard cards, tabs loaded with AJAX) as soon as they are added.
 */

const CHART_SELECTOR = '[data-glpi-chart]';

/**
 * @param {Object} params ECharts event parameters
 */
const openDataUrl = (params) => {
    const data_url = _.get(params, 'data.url', '');
    if (data_url.length > 0) {
        window.location.href = data_url;
    }
};

/**
 * Hide labels with a value of zero to avoid overlapping values
 *
 * @param {Object} param ECharts label formatter parameters
 */
const hideZeroLabel = (param) => {
    const raw_value = (param.data !== null && typeof param.data === 'object') ? param.data.value : param.data;
    return raw_value == 0 ? '' : raw_value;
};

/**
 * @param {number} value
 * @return {string|number}
 */
const shortenNumber = (value) => {
    if (value < 1e3) {
        return value;
    } else if (value < 1e6) {
        return `${value / 1e3}K`;
    }
    return `${value / 1e6}M`;
};

/**
 * In a wide card, the legend of a pie is displayed on the right side of the chart instead of below it
 *
 * @param {HTMLElement} target
 * @param {Object} chart ECharts instance
 */
const initPieSideLegend = (target, chart) => {
    const place_legend = () => {
        const width = target.clientWidth;
        const wide = width > target.clientHeight * 1.2;
        const center = wide ? ['32%', '50%'] : ['50%', '45%'];
        chart.setOption({
            'legend': wide
                ? {'orient': 'vertical', 'left': 'auto', 'right': 0, 'top': 'middle', 'textStyle': {'width': width * 0.3, 'overflow': 'truncate'}}
                : {'orient': 'horizontal', 'left': 'center', 'right': 'auto', 'top': 'bottom', 'textStyle': {'width': null, 'overflow': 'none'}},
            'series': [{'center': center}],
            'title': {'left': center[0], 'top': center[1]},
        });
        chart.resize();
    };
    place_legend();
    new ResizeObserver(() => {
        if (!chart.isDisposed()) {
            place_legend();
        }
    }).observe(target);
};

/**
 * ECharts automatic interval hides category labels that overlap.
 * When categories are wide enough, display all labels, truncated to the category width.
 *
 * @param {Object} chart ECharts instance
 * @param {Object} options ECharts options of the chart
 */
const showAllCategoryLabels = (chart, options) => {
    if (options.xAxis.data.length <= 1) {
        return;
    }
    const category_width = Math.abs(
        chart.convertToPixel({'xAxisIndex': 0}, 1)
        - chart.convertToPixel({'xAxisIndex': 0}, 0)
    );
    const show_all = category_width >= 60;
    chart.setOption({
        'xAxis': {
            'axisLabel': {
                'interval': show_all ? 0 : 'auto',
                'overflow': show_all ? 'truncate' : 'none',
                'width': show_all ? category_width - 6 : null,
            }
        }
    });
};

/**
 * Add to the chart options what can not be expressed in JSON (callbacks)
 *
 * @param {Object} settings content of the data-glpi-chart attribute
 * @return {Object} ECharts options
 */
const getChartOptions = (settings) => {
    const options = settings.options;

    if (settings.type === 'bar') {
        const palette = settings.palette ?? [];
        options.series.forEach((serie) => {
            if (settings.distributed) {
                serie['itemStyle'] = {
                    ...serie['itemStyle'],
                    'color': (param) => palette[param.dataIndex % palette.length]
                };
            }
            serie['label'] = {
                ...serie['label'],
                'formatter': hideZeroLabel,
            };
        });
        if (settings.horizontal) {
            options['xAxis'] = {
                ...options['xAxis'],
                'axisLabel': {
                    ...options['xAxis']['axisLabel'],
                    'formatter': shortenNumber,
                }
            };
        }
    } else if (settings.type === 'line') {
        options.series.forEach((serie) => {
            if (settings.show_points) {
                serie['symbol'] = (value) => value > 0 ? 'circle' : 'none';
            }
            if (settings.point_labels) {
                serie['label']['formatter'] = (param) => param.data.value == 0 ? '' : param.data.value;
            }
        });
    }

    return options;
};

/**
 * @param {HTMLElement} target chart container
 */
const initChart = (target) => {
    if (window.echarts === undefined || echarts.getInstanceByDom(target)) {
        return;
    }

    let settings;
    try {
        settings = JSON.parse(target.dataset.glpiChart);
    } catch (e) {
        console.error('Invalid chart settings', e);
        return;
    }

    const options = getChartOptions(settings);
    const chart = echarts.init(target);
    chart.setOption(options);
    chart.setOption({'toolbox': {'feature': {'myExportCsv': {'onclick': () => window.GLPI.Dashboard.exportChartToCsv(chart)}}}});

    switch (settings.type) {
        case 'pie':
            if (settings.side_legend) {
                initPieSideLegend(target, chart);
            }
            chart.on('click', openDataUrl);
            break;
        case 'sunburst':
            // A chart initialized in a hidden dashboard has no size, render it again once displayed
            new ResizeObserver(() => {
                if (!chart.isDisposed()) {
                    chart.resize();
                }
            }).observe(target);
            // A click on a node with sub-nodes zooms into it (or back, on the center), on a leaf it opens its search
            chart.on('click', (params) => {
                if (_.get(params, 'data.children', []).length === 0) {
                    openDataUrl(params);
                }
            });
            // A double click opens the search of any node
            chart.on('dblclick', openDataUrl);
            break;
        case 'bar':
            if (!settings.horizontal) {
                // The label width depends on the chart width, compute it again when the card is resized
                new ResizeObserver(() => {
                    if (!chart.isDisposed()) {
                        chart.resize();
                        showAllCategoryLabels(chart, options);
                    }
                }).observe(target);
            }
            chart.on('click', openDataUrl);
            break;
        default:
            chart.on('click', openDataUrl);
            break;
    }

    $(target).on('mouseover', () => {
        chart.setOption({'toolbox': {'show': true}});
    }).on('mouseout', () => {
        chart.setOption({'toolbox': {'show': false}});
    });
};

/**
 * @param {ParentNode} root
 */
const initCharts = (root) => {
    if (root instanceof Element && root.matches(CHART_SELECTOR)) {
        initChart(root);
    }
    root.querySelectorAll(CHART_SELECTOR).forEach(initChart);
};

initCharts(document);
new MutationObserver((mutations) => {
    mutations.forEach((mutation) => {
        mutation.addedNodes.forEach((node) => {
            if (node instanceof Element) {
                initCharts(node);
            }
        });
    });
}).observe(document.body, {childList: true, subtree: true});

export { initCharts };
