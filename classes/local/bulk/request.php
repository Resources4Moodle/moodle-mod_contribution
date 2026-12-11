<?php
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

namespace mod_contribution\local\bulk;

use mod_contribution\local\refused;
use mod_contribution\output\bulk_page;
use mod_contribution\output\decision_steps;
use moodle_url;

/**
 * A page's bulk actions read from the request, so each page stays thin (SPEC 23.11): the list with its filters and
 * check boxes; then, for the action chosen, its form (when it asks for more than a note or a value) or its confirmation
 * naming the action and how many items; then the action on each item and the summary of what was done and refused.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class request {
    /**
     * The filters the request names, for a provider's constructor.
     *
     * @param string[] $names The filters' names.
     * @return array name => value
     */
    public static function filters(array $names): array {
        $out = [];
        foreach ($names as $name) {
            $out[$name] = optional_param($name, '', PARAM_ALPHANUMEXT);
        }
        return $out;
    }

    /**
     * The items a request selects: those ticked, or every item that matches the filters.
     *
     * @param provider $provider The page.
     * @param string[] $ids The items ticked.
     * @param bool $matchall Every item that matches the filters.
     * @return string[]
     */
    public static function selection(provider $provider, array $ids, bool $matchall): array {
        $ids = array_map('strval', $ids);
        if ($matchall) {
            $ids = array_merge($ids, array_map('strval', array_keys($provider->items())));
        }
        return array_values(array_unique(array_filter($ids, fn($id) => $id !== '')));
    }

    /**
     * The whole page of a page's bulk actions: the work first (a redirect may end it), then the header, the heading,
     * the help and the body.
     *
     * @param provider $provider The page.
     * @param \renderer_base $output The renderer.
     * @return void
     */
    public static function output(provider $provider, \renderer_base $output): void {
        global $PAGE;
        $body = self::page($provider, $output);
        $PAGE->navbar->add(get_string('bulk_title', 'mod_contribution'));
        // The "select every item on this page" box (core's toggle of check boxes).
        $PAGE->requires->js_call_amd('core/checkbox-toggleall', 'init');
        echo $output->header();
        echo $output->heading(get_string('bulk_title_' . $provider->get_name(), 'mod_contribution'));
        echo $output->render(new \mod_contribution\output\help_panel('bulk' . str_replace('_', '', $provider->get_name())));
        echo $body;
        echo $output->footer();
    }

    /**
     * The body of the page's bulk actions.
     *
     * @param provider $provider The page.
     * @param \renderer_base $output The renderer.
     * @return string HTML.
     */
    public static function page(provider $provider, \renderer_base $output): string {
        $action = optional_param('bulkaction', '', PARAM_ALPHA);
        $back = $provider->bulk_url();
        if ($action === '') {
            return $output->render(new bulk_page($provider, optional_param('page', 0, PARAM_INT)));
        }
        $actions = $provider->actions();
        if (!isset($actions[$action])) {
            redirect($back, get_string('err_bulk_action', 'mod_contribution'), null, \core\output\notification::NOTIFY_ERROR);
        }
        $ids = self::selection(
            $provider,
            optional_param_array('ids', [], PARAM_ALPHANUMEXT),
            optional_param('matchall', 0, PARAM_BOOL)
        );
        $targets = trim(optional_param('targets', '', PARAM_RAW));
        if ($targets !== '') {
            // The selection carried by a confirmation or an action's form: each id cleaned again.
            $ids = array_values(array_unique(array_filter(array_map(
                fn($id) => clean_param(trim($id), PARAM_ALPHANUMEXT),
                explode(',', $targets)
            ), fn($id) => $id !== '')));
        }
        if (!$ids) {
            redirect($back, get_string('err_bulk_none', 'mod_contribution'), null, \core\output\notification::NOTIFY_ERROR);
        }
        $label = $actions[$action]->label;
        $form = $provider->form($action, $ids);
        if ($form) {
            // The action asks for its values in a form of its own; sending the form is the confirmation.
            if ($form->is_cancelled()) {
                redirect($back);
            }
            $data = $form->get_data();
            if (!$data) {
                return $form->render();
            }
            $params = (array)$data;
        } else {
            $params = ['note' => trim(optional_param('note', '', PARAM_RAW)),
                'value' => trim(optional_param('value', '', PARAM_RAW))];
            if (!optional_param('confirm', 0, PARAM_BOOL)) {
                require_sesskey();
                $question = get_string('bulk_confirm_question', 'mod_contribution', (object)['action' => $label,
                    'count' => count($ids), 'note' => $params['note'] === '' ? '-' : $params['note'],
                    'value' => $params['value'] === '' ? '-' : $params['value']]);
                return decision_steps::confirm($provider->bulk_url(), $question, ['bulkaction' => $action,
                    'targets' => implode(',', $ids), 'note' => $params['note'], 'value' => $params['value']], $back);
            }
        }
        require_sesskey();
        try {
            $out = runner::run($provider, $ids, $action, $params);
        } catch (refused $e) {
            redirect($back, $e->getMessage(), null, \core\output\notification::NOTIFY_ERROR);
        }
        $done = get_string('bulk_done', 'mod_contribution', (object)['action' => $label, 'done' => $out->done,
            'refused' => count($out->refused)]);
        return decision_steps::result($done, $out->refused, $provider->page_url());
    }
}
