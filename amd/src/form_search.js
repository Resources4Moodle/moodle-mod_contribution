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
 * Type-to-search for the activity's autocomplete fields (owner's decision D22): asks the server for the
 * people or teams whose name contains what was typed. The select element tells which search it wants
 * with data attributes: data-search ("people" or "teams"), data-cmid, data-roundid and data-scope
 * ("round" or "course", teams only).
 *
 * @module     mod_contribution/form_search
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import {getString} from 'core/str';

/**
 * Asks the server for the matches.
 *
 * @param {String} selector The select element's selector.
 * @param {String} query What was typed.
 * @param {Function} success Called with the matches, or with a message to show.
 * @param {Function} failure Called with the error.
 */
export const transport = (selector, query, success, failure) => {
    const element = document.querySelector(selector);
    const teams = element.dataset.search === 'teams';
    const args = {
        cmid: parseInt(element.dataset.cmid, 10),
        roundid: parseInt(element.dataset.roundid || '0', 10),
        query: query,
    };
    if (teams) {
        args.scope = element.dataset.scope || 'round';
    }
    Ajax.call([{
        methodname: teams ? 'mod_contribution_search_teams' : 'mod_contribution_search_people',
        args: args,
    }])[0]
        .then((result) => {
            if (result.matches.length) {
                // The best matches come first (the whole name, then names that start with the text), so
                // typing more of the name narrows a long list.
                success(result.matches);
                return null;
            }
            return getString('searchnomatch', 'mod_contribution');
        })
        .then((message) => {
            if (message) {
                success(message);
            }
            return null;
        })
        .catch(failure);
};

/**
 * Turns the matches into the autocomplete's options; a message passes through as it is.
 *
 * @param {String} selector The select element's selector.
 * @param {Array|String} results The matches, or a message.
 * @return {Array|String}
 */
export const processResults = (selector, results) => {
    if (!Array.isArray(results)) {
        return results;
    }
    return results.map((match) => ({value: match.id, label: match.label}));
};
