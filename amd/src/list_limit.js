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
 * Keeps the line of the round form that says how long a list a ranking method's settings allow in step with what the
 * teacher types: the server's own answer (lib.php, mod_contribution_output_fragment_list_limit()), so the rule is
 * written once.
 *
 * @module     mod_contribution/list_limit
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Fragment from 'core/fragment';
import Pending from 'core/pending';

/** @var {Number} PAUSE Milliseconds without typing before the server is asked. */
const PAUSE = 300;

/**
 * The settings of one method as the form holds them.
 *
 * @param {HTMLElement} form The form.
 * @param {String} prefix The start of the names of the method's fields.
 * @returns {Object} Setting => value.
 */
const settingsOf = (form, prefix) => {
    const settings = {};
    form.querySelectorAll(`[name^="${prefix}"]`).forEach((field) => {
        if (field.type !== 'checkbox' || field.checked) {
            settings[field.name.substring(prefix.length)] = field.value;
        }
    });
    return settings;
};

/** @var {Object|null} waiting The question about to be asked: {id: the timer's, pending}. */
let waiting = null;

/** @var {Number} asked How many questions were asked: an answer that comes after a later question is out of date. */
let asked = 0;

/**
 * Asks the server how long a list the settings allow now, and writes the answer.
 *
 * @param {HTMLElement} line The line.
 * @param {HTMLElement} form Its form.
 * @returns {Promise}
 */
const ask = async(line, form) => {
    const number = ++asked;
    const method = line.dataset.method;
    let html = '';
    try {
        html = await Fragment.loadFragment('mod_contribution', 'list_limit', line.dataset.contextid,
            {method: method, settings: JSON.stringify(settingsOf(form, `rank_${method}_`))});
    } catch (e) {
        // Without an answer the line would speak of other numbers than the form's: it stays empty.
        window.console.warn(e);
    }
    if (number === asked && html !== line.innerHTML) {
        // One sentence, escaped by the server.
        line.innerHTML = html;
    }
};

/**
 * Follows what is typed into the fields of a method that has such a line, in whatever form the page shows.
 */
export const init = () => {
    document.addEventListener('input', (e) => {
        const form = e.target.form;
        const line = [...(form ? form.querySelectorAll('[data-region="mod_contribution-listlimit"]') : [])]
            .find((one) => (e.target.name || '').startsWith(`rank_${one.dataset.method}_`));
        if (!line) {
            return;
        }
        if (waiting) {
            window.clearTimeout(waiting.id);
            waiting.pending.resolve();
        }
        const pending = new Pending('mod_contribution/list_limit');
        waiting = {pending: pending, id: window.setTimeout(() => {
            waiting = null;
            ask(line, form).then(pending.resolve).catch(pending.resolve);
        }, PAUSE)};
    });
};