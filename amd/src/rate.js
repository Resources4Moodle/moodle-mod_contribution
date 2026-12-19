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
 * The rating page (Section 8): moves by keyboard (Alt+Up, Alt+Down) and by dragging, announced to screen
 * readers; running totals; criteria as tabs; marks for the justifications needed; a check before
 * submitting (the server checks again and decides); an automatic draft save every 20 seconds and when a
 * field is left; the seconds of activity on the page.
 *
 * @module     mod_contribution/rate
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import SortableList from 'core/sortable_list';
import {call as fetchMany} from 'core/ajax';
import {getString} from 'core/str';
import jQuery from 'jquery';

/** @var {Number} AUTOSAVE Milliseconds between automatic draft saves. */
const AUTOSAVE = 20000;

/** @var {Number} IDLE Milliseconds without input after which time stops counting as active. */
const IDLE = 60000;

/**
 * The allocation id of a row key: "a12" is 12; a team-mate shown in a self-placement list ("u7") is 0.
 *
 * @param {String} key The row key.
 * @returns {Number}
 */
const allocationOf = (key) => (key && key.startsWith('a') ? parseInt(key.substring(1), 10) : 0);

/**
 * The page's state.
 *
 * @param {HTMLElement} root The page.
 * @returns {Object}
 */
const makeState = (root) => ({
    root: root,
    form: root.querySelector('#mod_contribution-rateform'),
    cmid: parseInt(root.dataset.cmid, 10),
    roundid: parseInt(root.dataset.roundid, 10),
    widget: root.dataset.widget,
    settings: JSON.parse(root.dataset.settings || '{}'),
    justify: root.dataset.justify,
    justifymin: parseInt(root.dataset.justifymin, 10),
    cap: parseInt(root.dataset.notobservedcap, 10),
    dirty: false,
    saving: false,
    active: 0,
    lastinput: Date.now(),
});

/**
 * Whether a person is marked "couldn't observe".
 *
 * @param {Object} state The page's state.
 * @param {Number} allocationid The pair.
 * @returns {Boolean}
 */
const isMarked = (state, allocationid) => {
    const box = state.root.querySelector(`[data-action="notobserved"][name="notobserved[${allocationid}]"]`);
    return !!(box && box.checked);
};

/**
 * Text length as the server counts it: tags removed, ends trimmed.
 *
 * @param {String} text The text.
 * @returns {Number}
 */
const textLength = (text) => text.replace(/<[^>]*>/g, '').trim().length;

/**
 * Says something to screen readers.
 *
 * @param {Object} state The page's state.
 * @param {String} text What to say.
 */
const announce = (state, text) => {
    const region = state.root.querySelector('[data-region="mod_contribution-announce"]');
    if (region) {
        region.textContent = text;
    }
};

/**
 * Renumbers an ordered list: places of the people observed, and the hidden field with the order.
 *
 * @param {Object} state The page's state.
 * @param {HTMLElement} list The list.
 */
const renumber = (state, list) => {
    let place = 0;
    const rows = [...list.querySelectorAll('li[data-key]')];
    rows.forEach((li) => {
        const id = allocationOf(li.dataset.key);
        const out = id > 0 && isMarked(state, id);
        li.classList.toggle('mod_contribution-notobserved', out);
        place += out ? 0 : 1;
        li.querySelector('[data-region="position"]').textContent = out ? '-' : String(place);
    });
    const selector = `[data-region="mod_contribution-listvalue"][data-card="${list.dataset.card}"]` +
        `[data-criterion="${list.dataset.criterion}"]`;
    const input = state.root.querySelector(selector);
    if (input) {
        input.value = rows.map((li) => li.dataset.key).join(',');
    }
};

/**
 * The values given, as the web service takes them, and the texts.
 *
 * @param {Object} state The page's state.
 * @returns {Object} {ratings, comments, lists}: lists holds, per card and criterion, the values by allocation id.
 */
const collect = (state) => {
    const ratings = [];
    const lists = [];
    const root = state.root;
    if (state.widget === 'list') {
        root.querySelectorAll('[data-region="mod_contribution-ranklist"]').forEach((list) => {
            const criterionid = parseInt(list.dataset.criterion, 10);
            const values = {};
            let place = 0;
            [...list.querySelectorAll('li[data-key]')].forEach((li) => {
                const id = allocationOf(li.dataset.key);
                if (id > 0 && isMarked(state, id)) {
                    return;
                }
                place++;
                if (id > 0) {
                    values[id] = place;
                    ratings.push({allocationid: id, criterionid: criterionid, value: place, notobserved: false});
                }
            });
            lists.push({list: list, card: list.dataset.card, criterionid: criterionid, values: values, size: place});
        });
    } else {
        const groups = root.querySelectorAll('[data-region="mod_contribution-numbers"], [data-region="mod_contribution-scale"]');
        groups.forEach((group) => {
            const criterionid = parseInt(group.dataset.criterion, 10);
            const values = {};
            const inputs = group.querySelectorAll('[data-region="mod_contribution-number"], input[type="radio"]:checked');
            inputs.forEach((input) => {
                const id = parseInt(input.dataset.allocationid || input.closest('[data-allocationid]').dataset.allocationid, 10);
                if (input.value === '' || isMarked(state, id)) {
                    return;
                }
                values[id] = parseFloat(input.value);
                ratings.push({allocationid: id, criterionid: criterionid, value: values[id], notobserved: false});
            });
            lists.push({list: group, card: group.dataset.card, criterionid: criterionid, values: values});
        });
    }
    root.querySelectorAll('[data-action="notobserved"]:checked').forEach((box) => {
        const id = parseInt(box.closest('[data-allocationid]').dataset.allocationid, 10);
        ratings.push({allocationid: id, criterionid: 0, value: null, notobserved: true});
    });
    const comments = [];
    root.querySelectorAll('[data-region="mod_contribution-person"]').forEach((person) => {
        const id = parseInt(person.dataset.allocationid, 10);
        const justification = person.querySelector('[data-region="mod_contribution-justification"]');
        const feedback = [];
        person.querySelectorAll('textarea[name^="feedback["]').forEach((area) => {
            const match = area.name.match(/\]\[([a-z]+)\]$/);
            if (match && area.value.trim() !== '') {
                feedback.push({prompt: match[1], text: area.value});
            }
        });
        comments.push({allocationid: id, justification: justification ? justification.value : '', feedback: feedback});
    });
    return {ratings: ratings, comments: comments, lists: lists};
};

/**
 * The people whose justification is needed for the values given: everyone observed, or those at an end of
 * a list (first and last place, highest and lowest number, lowest and highest step).
 *
 * @param {Object} state The page's state.
 * @param {Array} lists From collect().
 * @returns {Set} Allocation ids.
 */
const neededJustifications = (state, lists) => {
    const needed = new Set();
    if (state.justify === 'none') {
        return needed;
    }
    state.root.querySelectorAll('[data-region="mod_contribution-person"]').forEach((person) => {
        const id = parseInt(person.dataset.allocationid, 10);
        if (state.justify === 'all' && !isMarked(state, id)) {
            needed.add(id);
        }
    });
    if (state.justify === 'all') {
        return needed;
    }
    lists.forEach((item) => {
        const ids = Object.keys(item.values).map((id) => parseInt(id, 10));
        if (!ids.length) {
            return;
        }
        const selfplacement = item.list.dataset.selfplacement === '1';
        let ends = [];
        if (state.widget === 'scale') {
            const steps = parseInt(state.settings.steps || 5, 10);
            ends = ids.filter((id) => item.values[id] === 1 || item.values[id] === steps);
        } else if (selfplacement && state.widget === 'list') {
            ends = ids.filter((id) => item.values[id] === 1 || item.values[id] === item.size);
        } else if (!selfplacement) {
            const numbers = ids.map((id) => item.values[id]);
            const low = Math.min(...numbers);
            const high = Math.max(...numbers);
            ends = ids.filter((id) => item.values[id] === low || item.values[id] === high);
        }
        ends.forEach((id) => needed.add(id));
    });
    return needed;
};

/**
 * The evidence answers, nominations, reasons and confirmations (SPEC 23.3 to 23.5), as the web service takes them.
 *
 * @param {Object} state The page's state.
 * @returns {Object} {answers, nominations, reasons, flatreasons}
 */
const collectExtras = (state) => {
    const root = state.root;
    const answers = [];
    root.querySelectorAll('[data-region="mod_contribution-evidence"] input[type="radio"]:checked').forEach((radio) => {
        answers.push({
            allocationid: parseInt(radio.closest('[data-allocationid]').dataset.allocationid, 10),
            questionid: parseInt(radio.closest('[data-region="mod_contribution-evidence"]').dataset.questionid, 10),
            level: parseInt(radio.value, 10),
        });
    });
    const nominations = [];
    root.querySelectorAll('[data-region="mod_contribution-nominate"]').forEach((select) => {
        const match = select.name.match(/\[([a-z]+)\]$/);
        if (match && select.value !== '') {
            nominations.push({kind: match[1], userid: parseInt(select.value, 10)});
        }
    });
    const reasons = [];
    root.querySelectorAll('[data-region="mod_contribution-reason"]').forEach((area) => {
        if (area.value.trim() !== '') {
            reasons.push({allocationid: parseInt(area.closest('[data-allocationid]').dataset.allocationid, 10), text: area.value});
        }
    });
    const flatreasons = [];
    root.querySelectorAll('[data-region="mod_contribution-flat"] textarea').forEach((area) => {
        if (area.value.trim() !== '') {
            flatreasons.push({card: area.closest('[data-region="mod_contribution-flat"]').dataset.card, text: area.value});
        }
    });
    return {answers: answers, nominations: nominations, reasons: reasons, flatreasons: flatreasons};
};

/**
 * Whole numbers by the largest remainder, as the server proposes them (local\rating\evidence::largest_remainder()):
 * each share rounded down, the points left one each to the largest remainders, ties to the person shown first; all
 * weights 0 share equally.
 *
 * @param {Array} weights Items [allocation id, weight], in the order shown.
 * @param {Number} total The points to share.
 * @returns {Object} Allocation id => points.
 */
const largestRemainder = (weights, total) => {
    const out = {};
    if (!weights.length) {
        return out;
    }
    let sum = weights.reduce((s, item) => s + Math.max(0, item[1]), 0);
    const items = weights.map((item) => [item[0], sum > 0 ? Math.max(0, item[1]) : 1]);
    sum = sum > 0 ? sum : items.length;
    const rests = [];
    items.forEach((item, position) => {
        const exact = total * item[1] / sum;
        out[item[0]] = Math.floor(exact + 1e-9);
        rests.push({id: item[0], rest: Math.round((exact - out[item[0]]) * 1e9), position: position});
    });
    rests.sort((a, b) => (b.rest - a.rest) || (a.position - b.position));
    let left = total - Object.values(out).reduce((a, b) => a + b, 0);
    rests.forEach((item) => {
        if (left > 0) {
            out[item.id]++;
            left--;
        }
    });
    return out;
};

/**
 * The people of a card that take part in its proposed split: those with a reason field (everyone rated but oneself,
 * in a round with evidence questions) not marked "couldn't observe", in the order shown.
 *
 * @param {Object} state The page's state.
 * @param {HTMLElement} card The card.
 * @returns {HTMLElement[]}
 */
const splitPersons = (state, card) => [...card.querySelectorAll('[data-region="mod_contribution-person"]')]
    .filter((person) => person.querySelector('[data-region="mod_contribution-reason"]')
        && !isMarked(state, parseInt(person.dataset.allocationid, 10)));

/**
 * The split a card's answers propose (SPEC 23.3).
 *
 * @param {Object} state The page's state.
 * @param {HTMLElement} card The card.
 * @returns {Object} Allocation id => points.
 */
const proposalOf = (state, card) => {
    const weights = splitPersons(state, card).map((person) => {
        let score = 0;
        person.querySelectorAll('[data-region="mod_contribution-evidence"]').forEach((fieldset) => {
            const checked = fieldset.querySelector('input[type="radio"]:checked');
            score += parseFloat(fieldset.dataset.weight || '1') * (checked ? parseInt(checked.value, 10) : 0);
        });
        return [parseInt(person.dataset.allocationid, 10), score];
    });
    return largestRemainder(weights, parseInt(state.settings.total || 100, 10));
};

/**
 * Whether every question is answered about everyone of a card's split: only then is the proposal the rater's, and a
 * reason asked for points that differ from it.
 *
 * @param {Object} state The page's state.
 * @param {HTMLElement} card The card.
 * @returns {Boolean}
 */
const allAnswered = (state, card) => splitPersons(state, card).every((person) =>
    [...person.querySelectorAll('[data-region="mod_contribution-evidence"]')]
        .every((fieldset) => fieldset.querySelector('input[type="radio"]:checked')));

/**
 * A person's points field on a card.
 *
 * @param {HTMLElement} card The card.
 * @param {Number} id The pair.
 * @returns {HTMLElement|null}
 */
const pointsInput = (card, id) => card.querySelector(`[data-region="mod_contribution-number"][data-allocationid="${id}"]`);

/**
 * The points of a card's split: people not marked "couldn't observe", not oneself.
 *
 * @param {Object} state The page's state.
 * @param {HTMLElement} card The card.
 * @returns {Array} Items {id, input, label, value (a number or null)}.
 */
const splitPoints = (state, card) => {
    const group = card.querySelector('[data-region="mod_contribution-numbers"][data-selfplacement="0"]');
    if (!group) {
        return [];
    }
    return [...group.querySelectorAll('[data-region="mod_contribution-number"]')]
        .map((input) => ({id: parseInt(input.dataset.allocationid, 10), input: input}))
        .filter((item) => !isMarked(state, item.id))
        .map((item) => {
            const label = group.querySelector(`label[for="${item.input.id}"]`);
            return {id: item.id, input: item.input, label: label ? label.textContent.trim() : '',
                value: item.input.value === '' ? null : parseFloat(item.input.value)};
        });
};

/**
 * Brings the proposals, the reasons asked for and the automatic filling of a card up to date (SPEC 23.3): while the
 * rater has typed no points (or only the proposal's), the points follow the answers.
 *
 * @param {Object} state The page's state.
 * @param {HTMLElement} card The card.
 * @param {Boolean} fill Whether to fill the points from the proposal now.
 */
const updateProposal = async(state, card, fill) => {
    const persons = splitPersons(state, card);
    if (!persons.length) {
        return;
    }
    const proposal = proposalOf(state, card);
    const inputs = persons.map((p) => pointsInput(card, parseInt(p.dataset.allocationid, 10))).filter((i) => i && !i.disabled);
    const answered = card.querySelector('[data-region="mod_contribution-evidence"] input[type="radio"]:checked');
    const untouched = inputs.every((input) => input.value === '' || input.dataset.fromproposal === '1');
    if (inputs.length && (fill || (answered && untouched))) {
        inputs.forEach((input) => {
            input.value = String(proposal[parseInt(input.dataset.allocationid, 10)]);
            input.dataset.fromproposal = '1';
        });
    }
    const tolerance = parseFloat(card.dataset.tolerance || '0');
    const complete = allAnswered(state, card);
    for (const person of persons) {
        const id = parseInt(person.dataset.allocationid, 10);
        const line = person.querySelector('[data-region="mod_contribution-proposal"]');
        if (line) {
            line.textContent = await getString('proposal_points', 'mod_contribution', proposal[id]);
        }
        const input = pointsInput(card, id);
        const area = person.querySelector('[data-region="mod_contribution-reason"]');
        const label = person.querySelector(`label[for="${area.id}"]`);
        const mark = label ? label.querySelector('[data-region="required"]') : null;
        const differs = complete && input && input.value !== ''
            && Math.abs(parseFloat(input.value) - proposal[id]) > tolerance + 0.000001;
        if (mark) {
            mark.hidden = !differs;
        }
    }
};

/**
 * Whether a card's split is level or nearly so (SPEC 23.5, C3): at least two people, all given points, the highest less
 * the lowest at most the round's near-equal threshold (points per 100 of the total).
 *
 * @param {Object} state The page's state.
 * @param {HTMLElement} card The card.
 * @returns {Boolean}
 */
const isFlat = (state, card) => {
    const block = card.querySelector('[data-region="mod_contribution-flat"]');
    const points = splitPoints(state, card);
    if (!block || points.length < 2 || points.some((p) => p.value === null)) {
        return false;
    }
    const values = points.map((p) => p.value);
    const total = parseFloat(state.settings.total || 100);
    return 100 * (Math.max(...values) - Math.min(...values)) / total <= parseFloat(block.dataset.nearequal || '0') + 0.000001;
};

/**
 * Draws C1 for a card (SPEC 23.5): a bar per person against the line of an equal share, and its text in words.
 *
 * @param {Object} state The page's state.
 * @param {HTMLElement} card The card.
 */
const drawChart = async(state, card) => {
    const region = card.querySelector('[data-region="mod_contribution-chart"]');
    if (!region) {
        return;
    }
    const points = splitPoints(state, card);
    const total = parseFloat(region.dataset.total || state.settings.total || 100);
    const equal = points.length ? total / points.length : 0;
    const scale = Math.max(equal, ...points.map((p) => p.value || 0)) * 1.1 || 1;
    const ns = 'http://www.w3.org/2000/svg';
    const height = points.length * 22 + 6;
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', `0 0 300 ${height}`);
    svg.setAttribute('class', 'mod_contribution-chart');
    svg.setAttribute('focusable', 'false');
    points.forEach((p, i) => {
        const bar = document.createElementNS(ns, 'rect');
        bar.setAttribute('x', '0');
        bar.setAttribute('y', String(i * 22 + 3));
        bar.setAttribute('height', '16');
        bar.setAttribute('width', String(Math.max(0, (p.value || 0) / scale * 300)));
        bar.setAttribute('class', 'mod_contribution-chartbar');
        svg.appendChild(bar);
    });
    const line = document.createElementNS(ns, 'line');
    const x = String(equal / scale * 300);
    line.setAttribute('x1', x);
    line.setAttribute('x2', x);
    line.setAttribute('y1', '0');
    line.setAttribute('y2', String(height));
    line.setAttribute('class', 'mod_contribution-chartequal');
    svg.appendChild(line);
    region.querySelector('[data-region="mod_contribution-chartsvg"]').replaceChildren(svg);
    const list = region.querySelector('[data-region="mod_contribution-charttext"]');
    const items = await Promise.all(points.map((p) => {
        const a = {name: p.label, points: p.value === null ? '' : String(p.value),
            diff: Math.abs((p.value || 0) - equal).toFixed(1), equal: equal.toFixed(1)};
        let key = 'chart_none';
        if (p.value !== null && Math.abs(p.value - equal) < 0.05) {
            key = 'chart_equal';
        } else if (p.value !== null) {
            key = p.value > equal ? 'chart_above' : 'chart_below';
        }
        return getString(key, 'mod_contribution', a);
    }));
    list.replaceChildren(...items.map((text) => {
        const li = document.createElement('li');
        li.textContent = text;
        return li;
    }));
};

/**
 * Brings the evidence, the chart and the confirm step of every card up to date.
 *
 * @param {Object} state The page's state.
 */
const refreshSplits = async(state) => {
    for (const card of state.root.querySelectorAll('[data-region="mod_contribution-card"]')) {
        await updateProposal(state, card, false);
        await drawChart(state, card);
        const block = card.querySelector('[data-region="mod_contribution-flat"]');
        if (block) {
            const flat = isFlat(state, card);
            block.hidden = !flat && block.querySelector('textarea').value.trim() === '';
            block.querySelector('[data-region="required"]').hidden = !flat;
        }
    }
};

/**
 * Brings the marks, totals and progress line up to date.
 *
 * @param {Object} state The page's state.
 */
const refresh = async(state) => {
    const {lists} = collect(state);
    const needed = neededJustifications(state, lists);
    let people = 0;
    let rated = 0;
    let justified = 0;
    const criteria = new Set(lists.map((item) => item.criterionid)).size || 1;
    state.root.querySelectorAll('[data-region="mod_contribution-person"]').forEach((person) => {
        const id = parseInt(person.dataset.allocationid, 10);
        people++;
        const given = lists.filter((item) => item.values[id] !== undefined).length;
        rated += (isMarked(state, id) || given >= criteria) ? 1 : 0;
        const mark = person.querySelector('[data-region="required"]');
        if (mark) {
            mark.hidden = !needed.has(id);
        }
        const area = person.querySelector('[data-region="mod_contribution-justification"]');
        if (needed.has(id) && area && textLength(area.value) >= state.justifymin) {
            justified++;
        }
    });
    // Points: the running total and, under the rule "no ties" (SPEC 23.6), equal numbers marked.
    state.root.querySelectorAll('[data-region="mod_contribution-numbers"]').forEach(async(group) => {
        const inputs = [...group.querySelectorAll('[data-region="mod_contribution-number"]')];
        const filled = inputs.filter((input) => input.value !== '' && !input.disabled);
        const sum = filled.reduce((total, input) => total + (parseFloat(input.value) || 0), 0);
        const noties = state.settings.equalrule === 'noties';
        inputs.forEach((input) => {
            const twins = filled.filter((other) => other !== input && other.value === input.value);
            input.classList.toggle('is-invalid', noties && input.value !== '' && twins.length > 0);
        });
        const total = group.querySelector('[data-region="mod_contribution-total"]');
        if (total) {
            total.textContent = await getString('pointsleft', 'contributionrank_points', {sum: sum, total: group.dataset.total});
        }
    });
    const progress = state.root.querySelector('[data-region="mod_contribution-progress"]');
    if (progress) {
        progress.textContent = needed.size
            ? await getString('rate_progress', 'mod_contribution',
                {rated: rated, people: people, justified: justified, required: needed.size})
            : await getString('rate_progress_nojustify', 'mod_contribution', {rated: rated, people: people});
    }
    await refreshSplits(state);
};

/**
 * Notes a change: the next automatic save will send it.
 *
 * @param {Object} state The page's state.
 */
const changed = (state) => {
    state.dirty = true;
    state.lastinput = Date.now();
};

/**
 * Moves a person one place up or down in an ordered list, and says where they are now.
 *
 * @param {Object} state The page's state.
 * @param {HTMLElement} li The row.
 * @param {Number} direction -1 up, 1 down.
 */
const move = async(state, li, direction) => {
    const list = li.closest('[data-region="mod_contribution-ranklist"]');
    if (direction < 0 && li.previousElementSibling) {
        list.insertBefore(li, li.previousElementSibling);
    } else if (direction > 0 && li.nextElementSibling) {
        list.insertBefore(li.nextElementSibling, li);
    } else {
        return;
    }
    changed(state);
    renumber(state, list);
    li.focus();
    const rows = [...list.querySelectorAll('li[data-key]')];
    const label = li.querySelector('[data-region="label"]').textContent.trim();
    announce(state, await getString('rate_moved', 'mod_contribution',
        {label: label, position: rows.indexOf(li) + 1, count: rows.length}));
    await refresh(state);
};

/**
 * Saves a draft through the web service, when something changed since the last save.
 *
 * @param {Object} state The page's state.
 * @returns {Promise}
 */
const autosave = async(state) => {
    if (!state.dirty || state.saving) {
        return null;
    }
    const {ratings, comments} = collect(state);
    const extras = collectExtras(state);
    const seconds = state.active;
    state.saving = true;
    state.dirty = false;
    state.active = 0;
    const region = state.root.querySelector('[data-region="mod_contribution-autosave"]');
    try {
        const result = await fetchMany([{methodname: 'mod_contribution_save_ratings', args: {
            cmid: state.cmid, roundid: state.roundid, ratings: ratings, comments: comments, submit: false,
            activeseconds: seconds, auto: true, withextras: true, answers: extras.answers, nominations: extras.nominations,
            reasons: extras.reasons, flatreasons: extras.flatreasons,
        }}])[0];
        if (result.saved) {
            const time = new Date().toLocaleTimeString([], {hour: '2-digit', minute: '2-digit'});
            region.textContent = await getString('rate_autosaved', 'mod_contribution', time);
        } else {
            state.dirty = true;
            region.textContent = result.errors.length ? result.errors[0].message : '';
        }
        return result;
    } catch (e) {
        state.dirty = true;
        state.active += seconds;
        region.textContent = await getString('rate_autosavefailed', 'mod_contribution');
        return null;
    } finally {
        state.saving = false;
    }
};

/**
 * What stops the ratings from being submitted, as the page can tell (the server checks again).
 *
 * @param {Object} state The page's state.
 * @returns {Array} Items {key, args, focus}: a string key with its values, and the element to go to.
 */
const problems = (state) => {
    const found = [];
    const {lists} = collect(state);
    const marked = state.root.querySelectorAll('[data-action="notobserved"]:checked').length;
    if (marked > state.cap) {
        found.push({key: 'err_rate_notobservedcap', args: state.cap, focus: null});
    }
    const cardLabel = (key) => {
        const card = state.root.querySelector(`[data-region="mod_contribution-card"][data-card="${key}"] .card-title`);
        return card ? card.firstChild.textContent.trim() : '';
    };
    lists.forEach((item) => {
        const persons = [...state.root.querySelectorAll(
            `[data-region="mod_contribution-card"][data-card="${item.card}"] [data-region="mod_contribution-person"]`)];
        const expected = persons.filter((p) => !isMarked(state, parseInt(p.dataset.allocationid, 10))).length;
        const given = Object.keys(item.values).length;
        if (state.widget !== 'list' && given < expected) {
            found.push({key: 'rate_client_missing', args: cardLabel(item.card), focus: item.list});
            return;
        }
        if (item.list.dataset.total && item.list.querySelector('[data-region="mod_contribution-total"]')) {
            const numbers = Object.values(item.values);
            const sum = numbers.reduce((a, b) => a + b, 0);
            const total = parseInt(item.list.dataset.total, 10);
            const sorted = [...numbers].sort((a, b) => a - b);
            const gap = parseInt(state.settings.mingap || 1, 10);
            if (sum !== total) {
                found.push({key: 'err_points_sum', component: 'contributionrank_points', args: {sum: sum, total: total},
                    focus: item.list});
            }
            // The round's rule on equal points and its minimum spread (SPEC 23.6); a list of one is never held to them.
            const rule = state.settings.equalrule;
            const ties = rule === 'noties' ? sorted.length : 0;
            for (let i = 1; i < ties; i++) {
                if (sorted[i] === sorted[i - 1]) {
                    found.push({key: 'err_points_tie', component: 'contributionrank_points', args: null, focus: item.list});
                    break;
                }
                if (sorted[i] - sorted[i - 1] < gap) {
                    found.push({key: 'err_points_gap', component: 'contributionrank_points', args: gap, focus: item.list});
                    break;
                }
            }
            if (rule === 'notall' && sorted.length > 1 && sorted[0] === sorted[sorted.length - 1]) {
                found.push({key: 'err_points_allequal', component: 'contributionrank_points', args: null, focus: item.list});
            }
            const minspread = parseInt(state.settings.minspread || 0, 10);
            if (minspread > 0 && sorted.length > 1 && 100 * (sorted[sorted.length - 1] - sorted[0]) / total < minspread) {
                found.push({key: 'err_points_spread', component: 'contributionrank_points',
                    args: {spread: minspread, points: minspread * total / 100}, focus: item.list});
            }
        }
    });
    // Evidence first and the moment of rating (SPEC 23.3 to 23.5).
    state.root.querySelectorAll('[data-region="mod_contribution-card"]').forEach((card) => {
        const proposal = proposalOf(state, card);
        const tolerance = parseFloat(card.dataset.tolerance || '0');
        const complete = allAnswered(state, card);
        splitPersons(state, card).forEach((person) => {
            const id = parseInt(person.dataset.allocationid, 10);
            const name = person.querySelector('.mod_contribution-bold').textContent.trim();
            const fieldsets = [...person.querySelectorAll('[data-region="mod_contribution-evidence"]')];
            const unanswered = fieldsets.find((fieldset) => !fieldset.querySelector('input[type="radio"]:checked'));
            if (unanswered) {
                found.push({key: 'err_evidence_missing', args: name, focus: unanswered.querySelector('input')});
            }
            const input = pointsInput(card, id);
            const area = person.querySelector('[data-region="mod_contribution-reason"]');
            if (complete && input && input.value !== '' && Math.abs(parseFloat(input.value) - proposal[id]) > tolerance + 0.000001
                    && area.value.trim().length < 10) {
                found.push({key: 'err_evidence_reason', args: {name: name, points: input.value, proposal: proposal[id], min: 10},
                    focus: area});
            }
        });
        const block = card.querySelector('[data-region="mod_contribution-flat"]');
        if (block && isFlat(state, card) && block.querySelector('textarea').value.trim().length < parseInt(block.dataset.min, 10)) {
            found.push({key: 'err_rate_flat', args: {card: cardLabel(card.dataset.card), min: parseInt(block.dataset.min, 10)},
                focus: block.querySelector('textarea')});
        }
    });
    state.root.querySelectorAll('[data-region="mod_contribution-nominate"]').forEach((select) => {
        const match = select.name.match(/\[([a-z]+)\]$/);
        if (match && select.value === '' && !select.disabled) {
            found.push({key: 'err_nomination_missing_' + match[1], args: null, focus: select});
        }
    });
    const needed = neededJustifications(state, lists);
    state.root.querySelectorAll('[data-region="mod_contribution-person"]').forEach((person) => {
        const id = parseInt(person.dataset.allocationid, 10);
        const area = person.querySelector('[data-region="mod_contribution-justification"]');
        if (needed.has(id) && area && textLength(area.value) < state.justifymin) {
            const name = person.querySelector('.mod_contribution-bold').textContent.trim();
            found.push({key: 'err_rate_justify', args: {name: name, min: state.justifymin}, focus: area});
        }
        // What the person did well, when the round asks it of everyone observed.
        const welldone = person.querySelector('[data-region="mod_contribution-welldone"]');
        if (welldone && !isMarked(state, id) && textLength(welldone.value) < parseInt(welldone.dataset.min, 10)) {
            const name = person.querySelector('.mod_contribution-bold').textContent.trim();
            found.push({key: 'err_rate_welldone', args: {name: name, min: parseInt(welldone.dataset.min, 10)}, focus: welldone});
        }
    });
    return found;
};

/**
 * Shows what stops submitting, and moves the focus to the message.
 *
 * @param {Object} state The page's state.
 * @param {Array} found From problems().
 */
const showProblems = async(state, found) => {
    const box = state.root.querySelector('[data-region="mod_contribution-clienterrors"]');
    const messages = await Promise.all(found.map((p) => getString(p.key, p.component || 'mod_contribution', p.args)));
    const list = document.createElement('ul');
    list.className = 'mb-0';
    messages.forEach((message) => {
        const item = document.createElement('li');
        item.textContent = message;
        list.appendChild(item);
    });
    box.replaceChildren(list);
    box.hidden = false;
    box.setAttribute('tabindex', '-1');
    box.focus();
};

/**
 * Criteria as tabs: one list at a time, the arrow keys move between tabs.
 *
 * @param {HTMLElement} card The card.
 */
const setupTabs = (card) => {
    const tablist = card.querySelector('[data-region="mod_contribution-tabs"]');
    if (!tablist) {
        return;
    }
    const tabs = [...tablist.querySelectorAll('[role="tab"]')];
    const show = (tab) => {
        tabs.forEach((other) => {
            const on = other === tab;
            other.classList.toggle('active', on);
            other.setAttribute('aria-selected', on ? 'true' : 'false');
            other.tabIndex = on ? 0 : -1;
            card.querySelector('#' + other.dataset.panel).hidden = !on;
        });
    };
    tablist.hidden = false;
    show(tabs.find((tab) => tab.classList.contains('active')) || tabs[0]);
    tablist.addEventListener('click', (e) => {
        const tab = e.target.closest('[role="tab"]');
        if (tab) {
            show(tab);
        }
    });
    tablist.addEventListener('keydown', (e) => {
        const at = tabs.indexOf(document.activeElement);
        if (at < 0 || (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft')) {
            return;
        }
        e.preventDefault();
        const next = tabs[(at + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
        show(next);
        next.focus();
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
    const state = makeState(root);
    root.querySelectorAll('[data-region="mod_contribution-card"]').forEach(setupTabs);

    root.querySelectorAll('[data-region="mod_contribution-ranklist"]').forEach((list) => {
        if (list.querySelector('[data-drag-type="move"]')) {
            new SortableList(list, {moveHandlerSelector: '[data-drag-type="move"]'});
            // Renumbered when the drag has ended, not when the row is dropped: until then the list still holds core's
            // copy of the dragged row, and the hidden order would name that person twice, so the next Submit would be
            // refused (F6 of 1.0.3). DRAGEND comes after the copy is removed.
            jQuery(list).on(SortableList.EVENTS.DRAGEND, (event, info) => {
                if (info && info.dropped && info.positionChanged) {
                    changed(state);
                    renumber(state, list);
                    refresh(state);
                }
            });
        }
    });

    root.addEventListener('click', (e) => {
        const button = e.target.closest('[data-action="moveup"], [data-action="movedown"]');
        if (button) {
            e.preventDefault();
            move(state, button.closest('li[data-key]'), button.dataset.action === 'moveup' ? -1 : 1);
        }
        // "Use the proposal": the points of the card from the evidence answers (SPEC 23.3).
        const use = e.target.closest('[data-action="useproposal"]');
        if (use) {
            e.preventDefault();
            const card = use.closest('[data-region="mod_contribution-card"]');
            updateProposal(state, card, true).then(() => {
                changed(state);
                return refresh(state);
            }).catch(() => null);
        }
    });
    root.addEventListener('keydown', (e) => {
        state.lastinput = Date.now();
        const li = e.target.closest('li[data-movable="1"]');
        if (li && e.target === li && e.altKey && (e.key === 'ArrowUp' || e.key === 'ArrowDown')) {
            e.preventDefault();
            move(state, li, e.key === 'ArrowUp' ? -1 : 1);
        }
    });
    root.addEventListener('change', (e) => {
        if (e.target.matches('[data-action="notobserved"]')) {
            const person = e.target.closest('[data-allocationid]');
            const id = person.dataset.allocationid;
            root.querySelectorAll('[data-region="mod_contribution-ranklist"]').forEach((list) => renumber(state, list));
            root.querySelectorAll(`[data-region="mod_contribution-number"][data-allocationid="${id}"],
                [data-region="mod_contribution-scale"] fieldset[data-allocationid="${id}"]`).forEach((field) => {
                field.disabled = e.target.checked;
            });
        }
        changed(state);
        refresh(state);
    });
    root.addEventListener('input', (e) => {
        if (e.target.matches('[data-region="mod_contribution-number"]')) {
            // Points the rater typed no longer follow the proposal.
            delete e.target.dataset.fromproposal;
        }
        changed(state);
        refresh(state);
    });
    root.addEventListener('pointerdown', () => {
        state.lastinput = Date.now();
    });

    if (state.form) {
        state.form.addEventListener('submit', (e) => {
            const seconds = root.querySelector('[data-region="activeseconds"]');
            if (seconds) {
                seconds.value = String(state.active);
            }
            const submitter = e.submitter;
            if (!submitter || submitter.dataset.action !== 'submit') {
                return;
            }
            const found = problems(state);
            if (found.length) {
                e.preventDefault();
                showProblems(state, found);
            }
        });
    }

    window.setInterval(() => {
        if (document.visibilityState === 'visible' && Date.now() - state.lastinput < IDLE) {
            state.active++;
        }
    }, 1000);
    if (root.dataset.autosave === '1') {
        window.setInterval(() => autosave(state), AUTOSAVE);
        root.addEventListener('focusout', (e) => {
            if (e.target.matches('textarea, input')) {
                autosave(state);
            }
        });
    }
    refresh(state);
};
