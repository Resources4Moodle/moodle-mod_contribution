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

namespace mod_contribution\output;

use action_menu;
use action_menu_link_secondary;
use context_module;
use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use mod_contribution\local\features;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\status;
use moodle_url;
use pix_icon;
use stdClass;

/**
 * The rounds page (view.php?action=rounds, Section 5.2): a table of the activity's rounds with their
 * type, dates, status chips and next step (O5), and a menu of actions.
 *
 * Holders of mod/contribution:managerounds add, edit, copy, reorder, open, close and delete rounds;
 * holders of mod/contribution:viewreports see the table and the allocation preview only. Every menu
 * entry that changes something leads to a confirmation, whose button sends the change by POST (C7).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rounds_page implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var int The round whose dialogue opens at once (editround=, SPEC 22.6), or 0. */
    protected $openround;

    /**
     * Sets up the page.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param int $openround The round whose dialogue opens at once, or 0.
     */
    public function __construct(stdClass $contribution, context_module $context, int $openround = 0) {
        $this->contribution = $contribution;
        $this->context = $context;
        $this->openround = $openround;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/rounds_page.
     */
    public function export_for_template(renderer_base $output): array {
        global $DB, $USER;
        $cmid = (int)$this->context->instanceid;
        $cm = get_fast_modinfo($this->contribution->course)->get_cm($cmid);
        $canmanage = features::can('round_add', $this->contribution, $cm, $this->context, (int)$USER->id);
        $rounds = array_values(round_manager::get_rounds((int)$this->contribution->id));
        $types = round_manager::get_types();
        $statuses = status::activity($this->contribution, $this->context, (int)$USER->id);

        $items = [];
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $overrides = features::can('dateoverrides', $this->contribution, $cm, $this->context, (int)$USER->id);
        $allowed = \mod_contribution\local\group_access::allowed_groups($cm, (int)$USER->id);
        $openround = 0;
        foreach ($rounds as $index => $round) {
            $typename = isset($types[$round->roundtype]) ? $types[$round->roundtype]->get_name() : s($round->roundtype);
            $locked = lifecycle::is_locked($round);
            $name = format_string($round->name, true, ['context' => $this->context]);
            $status = $statuses->rounds[(int)$round->id];
            // The same count as the round's chip, with excused raters apart (audit item #64).
            [$done, $raters, $excused] = $locked ? status::submitted_counts($round) : [0, 0, 0];
            // Visible buttons (SPEC 22.6): the round's dialogue, and its overrides with their count.
            $canedit = features::can('round_edit', $this->contribution, $cm, $this->context, (int)$USER->id, $round);
            if ($canedit && (int)$round->id === $this->openround) {
                $openround = (int)$round->id;
            }
            $items[] = [
                'canedit' => $canedit,
                'editurl' => $canedit ? (new moodle_url('/mod/contribution/view.php', ['id' => $cmid, 'action' => 'rounds',
                    'editround' => $round->id]))->out(false) : null,
                'overridesurl' => $overrides ? (new moodle_url('/mod/contribution/overrides.php', ['id' => $cmid,
                    'roundid' => $round->id]))->out(false) : null,
                'overridescount' => $overrides ? \mod_contribution\local\participation\date_overrides::count_for_round(
                    $round,
                    $allowed
                ) : 0,
                'id' => (int)$round->id,
                'name' => $name,
                'typename' => $typename,
                'varname' => $round->varname,
                'enabled' => !empty($round->enabled),
                'countsforgrade' => !empty($round->countsforgrade),
                'opens' => self::open_text($round, $rounds),
                'due' => userdate((int)$round->timedue, $format),
                'cutoff' => userdate((int)$round->timecutoff, $format),
                'raters' => $locked ? get_string('ratersdone' . ($excused ? '_excused' : ''), 'mod_contribution', (object)[
                    'done' => $done, 'required' => $raters, 'excused' => $excused]) : null,
                'locked' => $locked,
                'chips' => status_export::chips($status->chips),
                'next' => status_export::next($status->next, $cmid, true),
                'actionmenu' => $output->render($this->action_menu($round, $index, count($rounds))),
            ];
        }

        $typeoptions = [];
        foreach ($types as $name => $type) {
            $typeoptions[] = ['value' => $name, 'name' => $type->get_name(), 'description' => $type->get_description()];
        }
        return [
            'cmid' => $cmid,
            'openround' => $openround,
            'selectclass' => theme_classes::select(),
            'canmanage' => $canmanage,
            'hasrounds' => !empty($items),
            'rounds' => $items,
            'types' => $typeoptions,
            'chips' => status_export::chips($statuses->chips),
            'next' => status_export::next($statuses->next, $cmid, true),
            'leadsurl' => features::can('leads', $this->contribution, $cm, $this->context, (int)$USER->id)
                ? (new moodle_url('/mod/contribution/leads.php', ['id' => $cmid]))->out(false) : null,
        ];
    }

    /**
     * The menu of actions on one round (core action menu). Entries that change something lead to the
     * confirmation on the rounds page. Each entry shows exactly when its action is allowed for the viewer
     * now (local\features, docs/FEATURES.md).
     *
     * @param stdClass $round The round.
     * @param int $index Its position.
     * @param int $count The number of rounds.
     * @return action_menu
     */
    protected function action_menu(stdClass $round, int $index, int $count): action_menu {
        global $USER;
        $cmid = (int)$this->context->instanceid;
        $cm = get_fast_modinfo($this->contribution->course)->get_cm($cmid);
        $can = fn(string $feature) => features::can(
            $feature,
            $this->contribution,
            $cm,
            $this->context,
            (int)$USER->id,
            $round
        );
        $name = format_string($round->name, true, ['context' => $this->context]);
        $rounds = new moodle_url('/mod/contribution/view.php', ['id' => $cmid, 'action' => 'rounds']);
        $menu = new action_menu();
        $menu->set_menu_trigger(get_string('roundactions', 'mod_contribution', $name));
        $menu->set_kebab_trigger(get_string('roundactions', 'mod_contribution', $name));
        $menu->attributes['class'] .= ' mod_contribution-roundmenu';
        $link = function (moodle_url $url, string $icon, string $label, array $attributes = []) use ($menu): void {
            $menu->add(new action_menu_link_secondary($url, new pix_icon($icon, ''), $label, $attributes));
        };
        if ($can('round_edit')) {
            $link($rounds, 't/edit', get_string('action_edit', 'mod_contribution', $name), [
                'data-action' => 'mod_contribution-editround', 'data-roundid' => $round->id, 'data-roundname' => $name]);
        }
        if ($can('allocation')) {
            $link(
                new moodle_url('/mod/contribution/allocation.php', ['id' => $cmid, 'roundid' => $round->id]),
                'i/preview',
                get_string('previewallocation', 'mod_contribution')
            );
        }
        // The round's outcome tags (M4.1, CS5).
        if ($can('tags')) {
            $link(
                new moodle_url('/mod/contribution/tags.php', ['id' => $cmid, 'roundid' => $round->id]),
                'i/outcomes',
                get_string('action_tags', 'mod_contribution')
            );
        }
        // A finished round's results, and their release round by round (M4).
        $results = new moodle_url('/mod/contribution/results.php', ['id' => $cmid, 'roundid' => $round->id]);
        if ($can('results_all') && \mod_contribution\local\calculation\engine::finished($round)) {
            $link($results, 'i/grades', get_string('action_results', 'mod_contribution', $name));
        }
        if ($can('release')) {
            $link(
                new moodle_url($results, ['do' => 'release']),
                't/check',
                get_string('action_release', 'mod_contribution', $name)
            );
        }
        if ($can('unrelease')) {
            $link(
                new moodle_url($results, ['do' => 'unrelease']),
                't/block',
                get_string('action_unrelease', 'mod_contribution', $name)
            );
        }
        $do = fn(string $action) => new moodle_url($rounds, ['do' => $action, 'roundid' => $round->id]);
        if ($can('round_copy')) {
            $link($do('duplicate'), 't/copy', get_string('action_duplicate', 'mod_contribution', $name));
        }
        if ($can('round_move') && $index > 0) {
            $link($do('moveup'), 't/up', get_string('action_moveup', 'mod_contribution', $name));
        }
        if ($can('round_move') && $index < $count - 1) {
            $link($do('movedown'), 't/down', get_string('action_movedown', 'mod_contribution', $name));
        }
        if ($can('round_open')) {
            $link($do('open'), 't/show', get_string('action_open', 'mod_contribution', $name));
        }
        if ($can('round_close')) {
            $link($do('close'), 't/hide', get_string('action_close', 'mod_contribution', $name));
        }
        if ($can('round_reopen')) {
            $link($do('reopen'), 't/show', get_string('action_reopen', 'mod_contribution', $name));
        }
        if ($can('round_delete')) {
            $link($do('delete'), 't/delete', get_string('action_delete', 'mod_contribution', $name), ['class' => 'text-danger']);
        }
        return $menu;
    }
    /**
     * When a round opens, in words.
     *
     * @param stdClass $round The round.
     * @param stdClass[] $rounds All rounds of the activity.
     * @return string
     */
    protected static function open_text(stdClass $round, array $rounds): string {
        if ($round->opentrigger === 'afterround') {
            foreach ($rounds as $other) {
                if ((int)$other->id === (int)$round->opentriggerref) {
                    return get_string('opens_afterround', 'mod_contribution', format_string($other->name));
                }
            }
        }
        if ($round->opentrigger === 'aftercmdue') {
            return get_string('opens_aftercmdue', 'mod_contribution');
        }
        return userdate((int)$round->timeopen, get_string('strftimedatetimeshort', 'langconfig'));
    }
}
