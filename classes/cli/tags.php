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

namespace mod_contribution\cli;

use mod_contribution\local\curriculum\tags as outcome_tags;
use mod_contribution\local\features;
use mod_contribution\local\refused;
use mod_contribution\outcome_evidence;
use stdClass;

/**
 * Outcome tags from the command line (cli/tags.php, M4.1; owner's decisions CS1 to CS7): a round's tags with
 * the curriculum the course follows, the entries it offers, setting one item's tags (the round's, or a
 * criterion's) with their shares, showing the outcomes to students, moving outdated tags to the current
 * curriculum, and the activity's evidence as reporting plugins read it. The user named by --asuser needs
 * what the page tags.php needs (local\features: the permission to manage rounds); the evidence needs the
 * permission to export the results, and a teacher limited to their own groups gets their teams' people only.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tags extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'tags';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'show' => ['cmid!', 'roundid!'],
            'terms' => ['cmid!', 'roundid!'],
            'set' => ['cmid!', 'roundid!', 'criterionid', 'tags', 'reason'],
            'showoutcomes' => ['cmid!', 'roundid!', 'value!'],
            'remap' => ['cmid!', 'roundid!', 'reason'],
            'evidence' => ['cmid!'],
        ];
    }

    /**
     * The capabilities the operator must hold for an action (SPEC 21.3): those the action asks of --asuser.
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        return \mod_contribution\local\features::CAPABILITIES[$action === 'evidence' ? 'export_results' : 'tags'];
    }

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return mixed The result.
     */
    protected function execute(string $action, array $options) {
        [$contribution, $context, $cm] = $this->load_activity($options);
        $actor = (int)$this->user->id;
        if ($action === 'evidence') {
            features::require_feature('export_results', $contribution, $cm, $context, $actor);
            return self::evidence((int)$cm->id, $this->allowed($cm));
        }
        $round = $this->load_round($contribution, $options);
        features::require_feature('tags', $contribution, $cm, $context, $actor, $round);
        $reason = (string)($options['reason'] ?? '');
        switch ($action) {
            case 'show':
                return self::shown($contribution, $round);
            case 'terms':
                return self::terms($contribution);
            case 'set':
                $count = outcome_tags::save_item(
                    $contribution,
                    $round,
                    (int)($options['criterionid'] ?? 0),
                    self::parse_tags((string)($options['tags'] ?? '')),
                    $reason,
                    $actor,
                    $this->allowed($cm)
                );
                return ['tags' => $count];
            case 'showoutcomes':
                $value = (string)$options['value'];
                if (!in_array($value, ['0', '1'], true)) {
                    throw new refused('err_cli_value', 'value');
                }
                outcome_tags::set_showoutcomes($round, $value === '1');
                return ['showoutcomes' => (int)$value];
            case 'remap':
                return (array)outcome_tags::remap($contribution, $reason, $actor, $this->allowed($cm));
        }
        return null;
    }

    /**
     * Reads --tags: entry keys separated by commas, each followed by "=" and its share in percent, or alone
     * for an equal split of what is left (CS4). Empty: no tags.
     *
     * @param string $value The option.
     * @return array entrykey => share or null
     * @throws refused err_cli_value when a part is not a key or its share is not a number.
     */
    public static function parse_tags(string $value): array {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $value)), 'strlen') as $part) {
            [$key, $share] = array_pad(explode('=', $part, 2), 2, null);
            $key = trim((string)$key);
            $share = $share === null ? null : trim($share);
            if ($key === '' || ($share !== null && !is_numeric($share))) {
                throw new refused('err_cli_value', 'tags');
            }
            $out[$key] = $share === null ? null : (float)$share;
        }
        return $out;
    }

    /**
     * A round's tags: the curriculum the course follows, whether the tags are locked and shown to students,
     * and per item (the round, and each criterion of a round ranked per criterion) its tags, own or inherited.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @return array
     */
    public static function shown(stdClass $contribution, stdClass $round): array {
        global $DB;
        $curriculum = outcome_tags::curriculum($contribution);
        $revision = $curriculum->revision;
        $items = [0 => format_string($round->name)];
        $method = \mod_contribution\rank\registry::exists((string)$round->rankmethod)
            ? \mod_contribution\rank\registry::get_method((string)$round->rankmethod) : null;
        if ($method && $method->uses_criteria()) {
            $criteria = $DB->get_records_menu('contribution_criteria', ['roundid' => $round->id], 'sortorder, id', 'id, name');
            foreach ($criteria as $id => $name) {
                $items[(int)$id] = format_string($name);
            }
        }
        $roundtags = outcome_tags::for_round((int)$round->id);
        $out = [];
        foreach ($items as $criterionid => $name) {
            $rows = [];
            foreach (outcome_tags::effective($roundtags, $criterionid) as $row) {
                $rows[] = ['entrykey' => (string)$row->entrykey, 'label' => (string)$row->label,
                    'share' => format_float((float)$row->share, 2), 'status' => (string)$row->status,
                    'outdated' => outcome_tags::outdated($row, $revision), 'inherited' => (bool)$row->inherited];
            }
            $out[] = ['criterionid' => $criterionid, 'item' => $name, 'tags' => $rows];
        }
        return ['curriculumplugin' => $curriculum->available,
            'record' => $revision ? (string)$revision->name : null,
            'revision' => $revision ? (string)$revision->revisionno : null,
            'locked' => outcome_tags::locked($round), 'showoutcomes' => (bool)$round->showoutcomes, 'items' => $out];
    }

    /**
     * The entries the course's curriculum offers, by level, course outcomes first (CS2).
     *
     * @param stdClass $contribution The activity.
     * @return array
     * @throws refused When there is no curriculum plugin, or the course follows no record.
     */
    public static function terms(stdClass $contribution): array {
        $curriculum = outcome_tags::curriculum($contribution);
        if (!$curriculum->revision) {
            throw new refused($curriculum->available ? 'err_tags_norecord' : 'err_tags_nostore');
        }
        $levels = [];
        foreach ($curriculum->levels as $level) {
            $entries = [];
            foreach ($level->entries as $key => $entry) {
                $entries[] = ['entrykey' => (string)$key, 'label' => outcome_tags::label($entry)];
            }
            $levels[] = ['level' => format_string($level->name), 'framework' => format_string($level->frameworkname),
                'entries' => $entries];
        }
        return ['record' => (string)$curriculum->revision->name, 'revision' => (string)$curriculum->revision->revisionno,
            'levels' => $levels];
    }

    /**
     * The activity's evidence (outcome_evidence::for_activity()), limited to the people of some groups.
     *
     * @param int $cmid The course module.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return array
     */
    public static function evidence(int $cmid, ?array $allowed): array {
        global $DB;
        $evidence = outcome_evidence::for_activity($cmid);
        if ($allowed !== null) {
            $members = [];
            if ($allowed) {
                [$in, $params] = $DB->get_in_or_equal($allowed);
                $members = array_flip(array_map('intval', $DB->get_fieldset_sql(
                    "SELECT DISTINCT userid FROM {groups_members} WHERE groupid $in",
                    $params
                )));
            }
            $evidence['students'] = array_intersect_key($evidence['students'], $members);
        }
        return $evidence;
    }
}
