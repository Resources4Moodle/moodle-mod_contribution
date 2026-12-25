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
 * The button "Use this set-up" on each recommended set-up of the activity form: it chooses the set-up in the list
 * "Template" and presses "Fill the form from this template", so that there is one way to fill the form.
 *
 * @module     mod_contribution/setups
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

const SELECTORS = {
    use: '[data-action="mod_contribution-usesetup"]',
    list: '[name="templateid"]',
    fill: '[name="applytemplate"]',
};

/**
 * Sets up the buttons.
 */
export const init = () => {
    document.addEventListener('click', (e) => {
        const button = e.target.closest(SELECTORS.use);
        if (!button) {
            return;
        }
        e.preventDefault();
        const form = button.closest('form');
        const list = form.querySelector(SELECTORS.list);
        list.value = button.dataset.templateid;
        // The form enables its own button when the list changes.
        list.dispatchEvent(new Event('change', {bubbles: true}));
        const fill = form.querySelector(SELECTORS.fill);
        fill.disabled = false;
        fill.click();
    });
};
