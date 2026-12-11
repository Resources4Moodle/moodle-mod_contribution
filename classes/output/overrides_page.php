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

use context_module;
use core\output\renderable;
use core\output\renderer_base;
use core\output\templatable;
use mod_contribution\local\features;
use mod_contribution\local\group_access;
use mod_contribution\local\participation\date_overrides;
use mod_contribution\local\participation\network;
use mod_contribution\local\round\round_manager;
use moodle_url;
use stdClass;

/**
 * The Overrides page (overrides.php, SPEC 22.1), rendered with the mod_contribution/overrides_page template: a filter by
 * round, and for each round (or the one chosen) its own dates, "Add a student override" and "Add a team override", and
 * the round's student overrides and team overrides with their dates, network address and note, each with Edit, Copy and
 * Delete. A teacher limited to their own groups sees the overrides of their students and teams only.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overrides_page implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var int The round chosen in the filter, or 0 for every round. */
    protected $roundid;

    /**
     * Sets up the page.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $roundid The round chosen, or 0 for every round.
     */
    public function __construct(stdClass $contribution, $cm, context_module $context, int $roundid = 0) {
        $this->contribution = $contribution;
        $this->cm = $cm;
        $this->context = $context;
        $this->roundid = $roundid;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/overrides_page.
     */
    public function export_for_template(renderer_base $output): array {
        global $USER;
        $userid = (int)$USER->id;
        $cmid = (int)$this->cm->id;
        $base = new moodle_url('/mod/contribution/overrides.php', ['id' => $cmid]);
        $allowed = group_access::allowed_groups($this->cm, $userid);
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $asround = get_string('override_asround', 'mod_contribution');
        $date = fn($time) => $time === null || $time === '' ? $asround : userdate((int)$time, $format);
        $filter = [['value' => 0, 'name' => get_string('override_allrounds', 'mod_contribution'),
            'selected' => $this->roundid === 0]];
        $rounds = [];
        $overrides = date_overrides::for_activity($this->contribution, 0, $allowed);
        foreach (round_manager::get_rounds((int)$this->contribution->id) as $round) {
            $name = format_string($round->name, true, ['context' => $this->context]);
            $filter[] = ['value' => (int)$round->id, 'name' => $name, 'selected' => $this->roundid === (int)$round->id];
            if ($this->roundid && $this->roundid !== (int)$round->id) {
                continue;
            }
            $canedit = features::can('dateoverride_edit', $this->contribution, $this->cm, $this->context, $userid, $round);
            $users = [];
            $teams = [];
            foreach ($overrides as $row) {
                if ((int)$row->roundid !== (int)$round->id) {
                    continue;
                }
                $item = [
                    'id' => (int)$row->id,
                    'who' => date_overrides::target_name($row, $this->context),
                    'timeopen' => $date($row->timeopen),
                    'timedue' => $date($row->timedue),
                    'timecutoff' => $date($row->timecutoff),
                    'network' => self::network_text($row),
                    'reason' => (string)($row->reason ?? ''),
                    'editurl' => $canedit ? (new moodle_url($base, ['do' => 'edit', 'overrideid' => $row->id]))->out(false) : null,
                    'copyurl' => $canedit ? (new moodle_url($base, ['do' => 'copy', 'overrideid' => $row->id]))->out(false) : null,
                    'deleteurl' => $canedit ? (new moodle_url($base, ['do' => 'delete', 'overrideid' => $row->id]))->out(false)
                        : null,
                ];
                if ((int)$row->userid) {
                    $users[] = $item;
                } else {
                    $teams[] = $item;
                }
            }
            $grants = self::grants($round, $allowed, $date);
            $add = fn(string $mode) => $canedit ? (new moodle_url($base, ['do' => 'add', 'roundid' => $round->id,
                'mode' => $mode]))->out(false) : null;
            $rounds[] = [
                'id' => (int)$round->id,
                'name' => $name,
                'dates' => get_string('override_rounddates', 'mod_contribution', (object)[
                    'open' => $round->opentrigger === 'date' ? userdate((int)$round->timeopen, $format)
                        : get_string('opens_trigger', 'mod_contribution'),
                    'due' => userdate((int)$round->timedue, $format), 'cutoff' => userdate((int)$round->timecutoff, $format),
                    'subnet' => network::items((string)($round->subnet ?? '')) ? network::normalise((string)$round->subnet)
                        : get_string('override_subnet_none', 'mod_contribution')]),
                'adduserurl' => $add('user'),
                'addgroupurl' => $add('group'),
                'users' => $users,
                'hasusers' => !empty($users),
                'teams' => $teams,
                'hasteams' => !empty($teams),
                'grants' => $grants,
                'hasgrants' => !empty($grants),
            ];
        }
        return [
            'cmid' => $cmid,
            'action' => $base->out(false),
            'selectclass' => theme_classes::select(),
            'filter' => $filter,
            'rounds' => $rounds,
            'hasrounds' => !empty($rounds),
            'limited' => $allowed !== null,
        ];
    }

    /**
     * The approved extensions and requests for more time that decide for a student or a team in a round (R103-22): they
     * give at least their dates on top of the overrides, and are changed on the page of extensions and excusals.
     *
     * @param stdClass $round The round.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param callable $date Formats a date.
     * @return array[] {who, timedue, timecutoff, decided}
     */
    public static function grants(stdClass $round, ?array $allowed, callable $date): array {
        global $DB;
        $latest = [];
        foreach (
            $DB->get_records(
                'contribution_excusal',
                ['roundid' => $round->id, 'status' => \mod_contribution\local\participation\excusals::APPROVED],
                'timedecided ASC, id ASC'
            ) as $row
        ) {
            $latest[$row->userid ? 'u' . (int)$row->userid : 'g' . (int)$row->groupid] = $row;
        }
        $out = [];
        foreach ($latest as $row) {
            if ($row->kind !== \mod_contribution\local\participation\excusals::EXTENSION) {
                continue;
            }
            $target = (object)['roundid' => (int)$round->id, 'userid' => (int)$row->userid, 'groupid' => (int)$row->groupid];
            if (!date_overrides::in_groups($target, $allowed)) {
                continue;
            }
            $out[] = ['who' => date_overrides::target_name($target), 'timedue' => $row->newdue ? $date($row->newdue) : '-',
                'timecutoff' => $row->newcutoff ? $date($row->newcutoff) : '-', 'decided' => $date($row->timedecided)];
        }
        return $out;
    }

    /**
     * An override's network address in words: as the round, no restriction, or its own list.
     *
     * @param stdClass $row The override.
     * @return string
     */
    public static function network_text(stdClass $row): string {
        $mode = in_array((string)($row->subnetmode ?? ''), network::MODES, true) ? (string)$row->subnetmode : network::ROUND;
        $text = get_string('override_subnet_' . $mode, 'mod_contribution');
        return $mode === network::OWN ? $text . ': ' . network::normalise((string)$row->subnet) : $text;
    }
}
