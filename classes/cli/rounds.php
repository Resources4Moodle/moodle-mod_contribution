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

use mod_contribution\rank\registry as methods;
use mod_contribution\local\refused;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\rules\rule;
use stdClass;

/**
 * Rounds from the command line (cli/rounds.php): list, show, create, update, copy, move, reorder,
 * delete, and apply a preset. Each action calls the round API (local\round\round_manager), which
 * also serves the rounds page and the round form.
 *
 * Round fields for create and update come as JSON in --data, with the field names of the round
 * table, plus "rules" (rows as in contribution_rule), "criteria" and "rankconfig".
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class rounds extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'rounds';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'list' => ['cmid!'],
            'show' => ['cmid!', 'roundid!'],
            'create' => ['cmid!', 'type!', 'data', 'preset'],
            'update' => ['cmid!', 'roundid!', 'data!'],
            'copy' => ['cmid!', 'roundid!'],
            'move' => ['cmid!', 'roundid!', 'direction!'],
            'reorder' => ['cmid!', 'order!'],
            'delete' => ['cmid!', 'roundid!', 'confirm'],
            'preset' => ['cmid!', 'roundid!', 'preset!'],
        ];
    }

    /**
     * The capabilities the operator must hold for an action (SPEC 21.3): those the action asks of --asuser.
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        return in_array($action, ['list', 'show'], true)
            ? ['mod/contribution:managerounds', 'mod/contribution:viewreports'] : ['mod/contribution:managerounds'];
    }

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return mixed
     */
    protected function execute(string $action, array $options) {
        [$contribution, $context, $cm] = $this->load_activity($options);
        $this->require_any($context, in_array($action, ['list', 'show'], true)
            ? ['mod/contribution:managerounds', 'mod/contribution:viewreports'] : ['mod/contribution:managerounds']);
        switch ($action) {
            case 'list':
                return array_values(array_map([self::class, 'summary'], round_manager::get_rounds((int)$contribution->id)));
            case 'show':
                return self::details($this->load_round($contribution, $options));
            case 'create':
                $type = (string)$options['type'];
                if (!\mod_contribution\local\round\type\registry::exists($type)) {
                    throw new refused('err_unknowntype', s($type));
                }
                $data = self::round_data(self::json_option($options, 'data'));
                if (!empty($options['preset'])) {
                    $data['preset'] = (string)$options['preset'];
                    $data['withpresetrules'] = true;
                }
                // The round API checks the data and refuses with every problem found; whole rounds need all groups
                // (DECISIONS M5.1-04).
                return self::details(round_manager::create_round($contribution, $type, $data, true, $this->allowed($cm)));
            case 'update':
                $round = $this->load_round($contribution, $options);
                $data = self::round_data(self::json_option($options, 'data'));
                if (
                    array_key_exists('timerelease', $data) && (int)$data['timerelease'] !== (int)$round->timerelease
                        && !\mod_contribution\local\features::can_release($cm, $context, (int)$this->user->id)
                ) {
                    // A release date needs the release capability and every group (audit item #33).
                    throw new refused('err_feature_capability');
                }
                return self::details(round_manager::update_round($contribution, $round, $data, true, $this->allowed($cm)));
            case 'copy':
                return self::details(round_manager::duplicate_round(
                    $contribution,
                    $this->load_round($contribution, $options),
                    $this->allowed($cm)
                ));
            case 'move':
                $round = $this->load_round($contribution, $options);
                if (!in_array($options['direction'], ['up', 'down'], true)) {
                    throw new refused('err_cli_value', 'direction');
                }
                $removed = round_manager::move_round(
                    $contribution,
                    (int)$round->id,
                    $options['direction'] === 'up' ? -1 : 1,
                    $this->allowed($cm)
                );
                return ['dependenciesremoved' => $removed,
                    'rounds' => array_values(array_map(
                        [self::class, 'summary'],
                        round_manager::get_rounds((int)$contribution->id)
                    ))];
            case 'reorder':
                $ids = array_filter(array_map('intval', explode(',', (string)$options['order'])));
                $removed = round_manager::reorder($contribution, $ids, $this->allowed($cm));
                return ['dependenciesremoved' => $removed,
                    'rounds' => array_values(array_map(
                        [self::class, 'summary'],
                        round_manager::get_rounds((int)$contribution->id)
                    ))];
            case 'delete':
                $round = $this->load_round($contribution, $options);
                self::require_confirm($options);
                round_manager::delete_round($contribution, $round, $this->allowed($cm));
                return ['deleted' => (int)$round->id];
            case 'preset':
                $round = $this->load_round($contribution, $options);
                return self::details(round_manager::apply_preset($contribution, $round, (string)$options['preset']));
        }
        return null;
    }

    /**
     * Round data from --data: round fields, rules as rule objects, criteria and the method settings.
     *
     * @param array $data Decoded JSON.
     * @return array
     */
    protected static function round_data(array $data): array {
        if (isset($data['rules'])) {
            $data['rules'] = array_map(fn($r) => rule::from_record((array)$r), array_values((array)$data['rules']));
        }
        return $data;
    }


    /**
     * One round in a list.
     *
     * @param stdClass $round The round.
     * @return array
     */
    public static function summary(stdClass $round): array {
        return [
            'id' => (int)$round->id,
            'position' => (int)$round->sortorder + 1,
            'name' => $round->name,
            'type' => $round->roundtype,
            'varname' => $round->varname,
            'status' => $round->status,
            'enabled' => (bool)$round->enabled,
            'countsforgrade' => (bool)$round->countsforgrade,
            'rankmethod' => $round->rankmethod,
            'timeopen' => (int)$round->timeopen,
            'timedue' => (int)$round->timedue,
            'timecutoff' => (int)$round->timecutoff,
        ];
    }

    /**
     * One round in full: its summary, settings, method configuration, rules and criteria.
     *
     * @param stdClass $round The round.
     * @return array
     */
    public static function details(stdClass $round): array {
        global $DB;
        $out = self::summary($round);
        $out['rankconfig'] = methods::exists((string)$round->rankmethod) ? methods::config($round->rankmethod, $round->rankconfig)
            : null;
        $out['preset'] = $round->preset;
        $out['rulesmode'] = $round->rulesmode;
        $out['rules'] = array_map(
            fn(rule $r) => ['sentence' => $r->to_sentence()] + (array)$r->to_record((int)$round->id),
            round_manager::get_rules((int)$round->id)
        );
        $out['criteria'] = array_values(array_map(fn($c) => ['id' => (int)$c->id, 'name' => $c->name,
            'weight' => (float)$c->weight], $DB->get_records('contribution_criteria', ['roundid' => $round->id], 'sortorder, id')));
        return $out;
    }
}
