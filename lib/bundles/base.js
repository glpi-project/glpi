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

// Font-Awesome
require('@fortawesome/fontawesome-free/css/all.css');

// Animate.css
require('animate.css/animate.css');

// jQuery
// '$' and 'jQuery' objects have to be declared in global scope
window.$ = window.jQuery = require('jquery');

require('jquery-migrate');
window.$.migrateMute  = true;
window.$.migrateTrace = false;

// jQuery plugins
require('fittext.js');

// jQuery UI widgets required by
// - jquery-file-upload (widget)
// - jquery.fancytree (widget, position, jquery-patch, keycode, scroll-parent, unique-id)
require('jquery-ui/ui/widget');
require('jquery-ui/ui/position');
require('jquery-ui/ui/jquery-patch');
require('jquery-ui/ui/keycode');
require('jquery-ui/ui/scroll-parent');
require('jquery-ui/ui/unique-id');

// jQuery fancttree
require('jquery.fancytree');
require('jquery.fancytree/dist/modules/jquery.fancytree.grid');
require('jquery.fancytree/dist/modules/jquery.fancytree.filter');
require('jquery.fancytree/dist/modules/jquery.fancytree.glyph');
require('jquery.fancytree/dist/modules/jquery.fancytree.persist');
import 'jquery.fancytree/dist/skin-awesome/ui.fancytree.css';

// Tabler
import {bootstrap} from '@tabler/core';
window.bootstrap = bootstrap;

// qTip2
require('qtip2');
require('qtip2/dist/jquery.qtip.css');

// color input
require('spectrum-colorpicker2/dist/spectrum.css');
require('spectrum-colorpicker2');

// Select2
// use full for compat; see https://select2.org/upgrading/migrating-from-35
require('select2/dist/js/select2.full');
// The jquery-mousewheel bundled in select2.full reads the font size on each select2 init, forcing a full page style recalc.
const original_get_line_height = $.event.special.mousewheel.getLineHeight;
let mousewheel_line_height = null;
$.event.special.mousewheel.getLineHeight = function (elem) {
   mousewheel_line_height ??= original_get_line_height.call(this, elem);
   return mousewheel_line_height;
};
// Apply CSS classes to dropdown based on select tag classes
$.fn.select2.defaults.set(
   'adaptDropdownCssClass',
   function (cls) {
      return cls.replace('form-select', 'select-dropdown');
   }
);

// Screen reader fixes for Select2 dropdowns.
// Select2 announces the highlighted option through the `aria-activedescendant` attribute
// of the focused element, which must reference the `id` of the highlighted option.
{
   const Results = $.fn.select2.amd.require('select2/results');
   const DropdownSearch = $.fn.select2.amd.require('select2/dropdown/search');

   // Results loaded through AJAX are not normalized by Select2 (4.0.x) or are normalized
   // without their data adapter (4.1.0), so they have no `_resultId`: the rendered options
   // have no `id` and the highlighted option is never referenced by `aria-activedescendant`.
   const renderOption = Results.prototype.option;
   Results.prototype.option = function (data) {
      if (data._resultId == null && data.id != null && data.id !== '') {
         const results_id = this.$results.attr('id') || '';
         data._resultId = this.data.generateResultId(
            { id: results_id.replace(/-results$/, '') },
            data
         );
      }
      return renderOption.call(this, data);
   };

   // The search field of the dropdown is hidden when there are fewer results than
   // `minimumResultsForSearch` (`ajax_limit_count` for AJAX dropdowns). When this happens
   // after the dropdown was opened, the focus was in the search field and is lost:
   // the keyboard navigation no longer works. Give the focus back to the selection, which
   // handles the keyboard navigation and the `aria-activedescendant` attribute itself.
   const bindSearch = DropdownSearch.prototype.bind;
   DropdownSearch.prototype.bind = function (decorated, container, $container) {
      bindSearch.call(this, decorated, container, $container);

      container.on('results:all', () => {
         const search_container = this.$searchContainer.get(0);
         const search = this.$search.get(0);
         if (
            !container.isOpen()
            || !search_container.classList.contains('select2-search--hide')
            || (document.activeElement !== search && document.activeElement !== document.body)
         ) {
            return;
         }
         container.selection.$selection.trigger('focus');
      });
   };
}

//Loadash
//'_' object has to be declared in global scope
window._ = require('lodash');

// gettext.js
// add translation function into global scope
// signature is almost the same as for PHP functions, but accept extra arguments for string variables
window.i18n = require('gettext.js/lib/gettext').default({domain: 'glpi'});

const escape_msgid = function (msgid) {
    return msgid.replace(/%(\d+)\$/g, '%%$1\$');
};

window.__ = function (msgid, domain /* , extra */) {
    domain = typeof(domain) !== 'undefined' ? domain : 'glpi';
    var text = i18n.dcnpgettext.apply(
        i18n,
        [domain, undefined, escape_msgid(msgid), undefined, undefined].concat(Array.prototype.slice.call(arguments, 2))
    );
    return _.escape(text);
};

window._n = function (msgid, msgid_plural, n, domain /* , extra */) {
    domain = typeof(domain) !== 'undefined' ? domain : 'glpi';
    var text = i18n.dcnpgettext.apply(
        i18n,
        [domain, undefined, escape_msgid(msgid), escape_msgid(msgid_plural), n].concat(Array.prototype.slice.call(arguments, 4))
    );
    return _.escape(text);
};
window._x = function (msgctxt, msgid, domain /* , extra */) {
    domain = typeof(domain) !== 'undefined' ? domain : 'glpi';
    var text = i18n.dcnpgettext.apply(
        i18n,
        [domain, msgctxt, escape_msgid(msgid), undefined, undefined].concat(Array.prototype.slice.call(arguments, 3))
    );
    return _.escape(text);
};
window._nx = function (msgctxt, msgid, msgid_plural, n, domain /* , extra */) {
    domain = typeof(domain) !== 'undefined' ? domain : 'glpi';
    var text = i18n.dcnpgettext.apply(
        i18n,
        [domain, msgctxt, escape_msgid(msgid), escape_msgid(msgid_plural), n].concat(Array.prototype.slice.call(arguments, 5))
    );
    return _.escape(text);
};
