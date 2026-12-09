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

namespace mod_contribution\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/**
 * The team leads page's form (D10): one "Lead" tick box per member of each team shown. With more teams than
 * a page holds (owner's answer to M3.1-OI-4, "Search box and paging"), the buttons that move to another page
 * submit the form, so the ticks of the page are saved before the next one shows and none is lost.
 *
 * Custom data: teams (groupid => {id, name, members: [userid => full name]}), leads (groupid =>
 * [userid => userid]), readonly (true when the leads come from a role), page (from 0) and pages, the pages'
 * labels (page => text) for the "Go to" list.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class leads_form extends \moodleform {
    /**
     * Defines the form.
     *
     * @return void
     */
    public function definition() {
        $mform = $this->_form;
        $teams = $this->_customdata['teams'] ?? [];
        $leads = $this->_customdata['leads'] ?? [];
        $readonly = !empty($this->_customdata['readonly']);
        $page = (int)($this->_customdata['page'] ?? 0);
        $pages = (int)($this->_customdata['pages'] ?? 1);

        $mform->addElement('hidden', 'id', $this->_customdata['cmid'] ?? 0);
        $mform->setType('id', PARAM_INT);
        if (!$teams) {
            $mform->addElement('static', 'noteams', '', get_string('leads_noteams', 'mod_contribution'));
            return;
        }
        foreach ($teams as $team) {
            $mform->addElement('header', 'team_' . $team->id, $team->name);
            $mform->setExpanded('team_' . $team->id, true);
            if (!$team->members) {
                $mform->addElement('static', 'empty_' . $team->id, '', get_string('leads_emptyteam', 'mod_contribution'));
                continue;
            }
            foreach ($team->members as $userid => $name) {
                $field = "lead[{$team->id}][{$userid}]";
                $mform->addElement('advcheckbox', $field, $name, get_string('leads_islead', 'mod_contribution'));
                $mform->setDefault($field, isset($leads[$team->id][$userid]) ? 1 : 0);
                if ($readonly) {
                    $mform->freeze($field);
                }
            }
        }
        if ($readonly) {
            return;
        }
        $buttons = [$mform->createElement('submit', 'submitbutton', get_string('leads_save', 'mod_contribution'))];
        if ($page > 0) {
            $buttons[] = $mform->createElement('submit', 'prevpage', get_string('leads_previous', 'mod_contribution'));
        }
        if ($page < $pages - 1) {
            $buttons[] = $mform->createElement('submit', 'nextpage', get_string('leads_next', 'mod_contribution'));
        }
        $mform->addGroup($buttons, 'buttonar', '', ' ', false);
        $mform->closeHeaderBefore('buttonar');
        if ($pages > 1) {
            $labels = $this->_customdata['pagelabels'] ?? [];
            $options = [];
            for ($i = 0; $i < $pages; $i++) {
                $options[$i] = $labels[$i] ?? get_string('leads_goto', 'mod_contribution', $i + 1);
            }
            $mform->addGroup([
                $mform->createElement('select', 'gotopage', get_string('leads_gotopage', 'mod_contribution'), $options),
                $mform->createElement('submit', 'gopage', get_string('leads_gopage', 'mod_contribution')),
            ], 'pagingar', get_string('leads_gotopage', 'mod_contribution'), ' ', false);
            $mform->setDefault('gotopage', $page);
            $mform->addHelpButton('pagingar', 'leads_gotopage', 'mod_contribution');
        }
    }

    /**
     * The ticked leads per team.
     *
     * @return array|null groupid => int[] userids, or null when nothing was submitted.
     */
    public function get_leads(): ?array {
        $data = $this->get_data();
        if (!$data) {
            return null;
        }
        $out = [];
        foreach (array_keys($this->_customdata['teams'] ?? []) as $groupid) {
            $out[$groupid] = [];
            foreach ((array)($data->lead[$groupid] ?? []) as $userid => $value) {
                if ($value) {
                    $out[$groupid][] = (int)$userid;
                }
            }
        }
        return $out;
    }

    /**
     * The page to show once the ticks are saved: the previous or next one, the one chosen in "Go to", or null to
     * stay on this page ("Save leads").
     *
     * @return int|null The page, from 0.
     */
    public function get_target_page(): ?int {
        $data = $this->get_data();
        if (!$data) {
            return null;
        }
        $page = (int)($this->_customdata['page'] ?? 0);
        $pages = (int)($this->_customdata['pages'] ?? 1);
        if (!empty($data->prevpage)) {
            return max(0, $page - 1);
        }
        if (!empty($data->nextpage)) {
            return min($pages - 1, $page + 1);
        }
        if (!empty($data->gopage)) {
            return min($pages - 1, max(0, (int)($data->gotopage ?? 0)));
        }
        return null;
    }
}
