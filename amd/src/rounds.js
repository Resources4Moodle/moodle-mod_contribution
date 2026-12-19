// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * The rounds page: the round form in a dialogue, and reordering rounds by dragging.
 *
 * @module     mod_contribution/rounds
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import ModalForm from 'core_form/modalform';
import SortableList from 'core/sortable_list';
import Notification from 'core/notification';
import {call as fetchMany} from 'core/ajax';
import {getString} from 'core/str';
import jQuery from 'jquery';

/**
 * Opens the round form in a dialogue; the page reloads when it is saved, without the round it was opened for in its
 * address (editround), so the dialogue does not open again.
 *
 * @param {Number} cmid The course module id.
 * @param {Object} args roundtype for a new round, or roundid.
 * @param {Promise} title The dialogue's title.
 * @param {HTMLElement} returnFocus Where the focus goes back when the dialogue closes.
 */
const openForm = (cmid, args, title, returnFocus) => {
    const form = new ModalForm({
        formClass: 'mod_contribution\\form\\round_form',
        args: Object.assign({cmid: cmid}, args),
        modalConfig: {title: title},
        returnFocus: returnFocus,
    });
    form.addEventListener(form.events.FORM_SUBMITTED, () => {
        const url = new URL(window.location.href);
        if (url.searchParams.has('editround')) {
            url.searchParams.delete('editround');
            window.location.href = url.toString();
        } else {
            window.location.reload();
        }
    });
    form.show();
};

/**
 * Puts a dragged row back where the drag started, after the server refused the new order: the table then shows the
 * order that is stored.
 *
 * @param {Object} info The drag as core/sortable_list describes it (element, sourceList, sourceNextElement: jQuery).
 */
const putBack = (info) => {
    const next = info.sourceNextElement && info.sourceNextElement.length ? info.sourceNextElement[0] : null;
    info.sourceList[0].insertBefore(info.element[0], next);
};

/**
 * Saves a new order of the rounds, then reloads the page; the page then says how many dependencies of rounds
 * not yet opened the new order removed. A new order that would move rounds that have opened is refused by the
 * server, which says why: the row goes back to its place and the reason shows under a plain title.
 *
 * @param {Number} cmid The course module id.
 * @param {HTMLElement} rows The table body.
 * @param {Object} info The drag as core/sortable_list describes it.
 * @returns {Promise}
 */
const saveOrder = (cmid, rows, info) => {
    const roundids = [...rows.querySelectorAll('tr[data-roundid]')].map((row) => parseInt(row.dataset.roundid, 10));
    return fetchMany([{methodname: 'mod_contribution_reorder_rounds', args: {cmid: cmid, roundids: roundids}}])[0]
        .then((result) => {
            const url = new URL(window.location.href);
            url.searchParams.delete('removeddeps');
            if (result.removeddependencies > 0) {
                url.searchParams.set('removeddeps', result.removeddependencies);
            }
            window.location.href = url.toString();
            return result;
        })
        .catch(async(error) => {
            putBack(info);
            if (error && error.errorcode && error.message) {
                // A refusal: its message says why; its code is no title for a person.
                return Notification.alert(await getString('error', 'core'), error.message);
            }
            return Notification.exception(error);
        });
};

/**
 * Sets up the page.
 *
 * @param {String} selector The page's root element.
 */
export const init = (selector) => {
    const root = document.querySelector(selector);
    if (!root) {
        return;
    }
    const cmid = parseInt(root.dataset.cmid, 10);

    root.addEventListener('click', (e) => {
        const add = e.target.closest('[data-action="mod_contribution-addround"]');
        if (add) {
            e.preventDefault();
            const select = root.querySelector('#mod_contribution-roundtype');
            const name = select.options[select.selectedIndex].text;
            openForm(cmid, {roundtype: select.value}, getString('addroundtitle', 'mod_contribution', name), add);
            return;
        }
        const edit = e.target.closest('[data-action="mod_contribution-editround"]');
        if (edit) {
            e.preventDefault();
            openForm(cmid, {roundid: parseInt(edit.dataset.roundid, 10)},
                getString('editroundtitle', 'mod_contribution', edit.dataset.roundname), edit);
        }
    });

    // A link from another page (the activity's Settings, its main page) names the round whose dialogue opens at once,
    // at Basics (SPEC 22.6, 22.7).
    const openround = parseInt(root.dataset.openround || '0', 10);
    if (openround > 0) {
        const edit = root.querySelector('button[data-action="mod_contribution-editround"][data-roundid="' + openround + '"]');
        if (edit) {
            openForm(cmid, {roundid: openround}, getString('editroundtitle', 'mod_contribution', edit.dataset.roundname), edit);
        }
    }

    const rows = root.querySelector('[data-region="mod_contribution-roundrows"]');
    if (rows && rows.querySelector('[data-drag-type="move"]')) {
        new SortableList(rows, {moveHandlerSelector: '[data-drag-type="move"]'});
        // The order is read when the drag has ended, not when the row is dropped: until then the table still holds
        // core's copy of the dragged row, so the round would be sent twice and refused (F5 of 1.0.3). DRAGEND comes
        // after the copy is removed, for a drag with the mouse or a finger and for the move dialogue alike.
        jQuery(rows).on(SortableList.EVENTS.DRAGEND, (event, info) => {
            if (info && info.dropped && info.positionChanged) {
                saveOrder(cmid, rows, info);
            }
        });
    }
};
