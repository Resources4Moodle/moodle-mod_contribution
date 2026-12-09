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
 * The "Create teams..." button of the activity form: makes groups and a grouping in a dialogue and
 * selects the new grouping as the team grouping.
 *
 * @module     mod_contribution/create_teams
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import ModalForm from 'core_form/modalform';
import Notification from 'core/notification';
import {add as addToast} from 'core/toast';
import {getString} from 'core/str';

/**
 * Adds the new grouping to the team grouping menu and selects it. When lines of a list were skipped,
 * the message lists every one with its reason and stays on the page; otherwise a toast says what was made.
 *
 * @param {Object} result The dialogue's result: groupingid, groupingname, message, skipped.
 */
const selectGrouping = (result) => {
    const select = document.querySelector('select[name="teamgrouping"]');
    if (select) {
        select.add(new Option(result.groupingname, String(result.groupingid), true, true));
        select.value = String(result.groupingid);
        select.dispatchEvent(new Event('change', {bubbles: true}));
    }
    if (result.skipped) {
        Notification.addNotification({message: result.message, type: 'warning'});
    } else {
        addToast(result.message);
    }
};

/**
 * Sets up the button.
 *
 * @param {Number} courseid The course.
 */
export const init = (courseid) => {
    const button = document.querySelector('[data-action="mod_contribution-createteams"]');
    if (!button) {
        return;
    }
    button.addEventListener('click', (e) => {
        e.preventDefault();
        const form = new ModalForm({
            formClass: 'mod_contribution\\form\\create_teams_form',
            args: {courseid: courseid},
            modalConfig: {title: getString('createteams', 'mod_contribution')},
            returnFocus: button,
        });
        form.addEventListener(form.events.FORM_SUBMITTED, (event) => selectGrouping(event.detail));
        form.show();
    });
};
