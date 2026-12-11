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
use stdClass;

/**
 * One action over a selection (SPEC 23.11): each item checked on its own and acted on through the page's single action,
 * so it logs its own event; the result lists what was done and what was refused, with each reason. An item that changed
 * meanwhile (another teacher, the activity's lock taken) is refused with the single action's own words.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class runner {
    /**
     * Runs an action over some items.
     *
     * @param provider $provider The page.
     * @param string[] $ids The items selected (those the page does not list now are refused).
     * @param string $action The action.
     * @param array $params The action's values.
     * @return stdClass {done (int), refused: [{item, reason}]}
     * @throws refused When the action is not one the teacher may take here.
     */
    public static function run(provider $provider, array $ids, string $action, array $params): stdClass {
        if (!isset($provider->actions()[$action])) {
            throw new refused('err_bulk_action');
        }
        if ($error = $provider->check_params($action, $params)) {
            throw new refused($error);
        }
        $items = $provider->items();
        $out = (object)['done' => 0, 'refused' => []];
        foreach (array_unique(array_map('strval', $ids)) as $id) {
            $label = $items[$id] ?? get_string('bulk_item_gone', 'mod_contribution', s($id));
            $reason = isset($items[$id]) ? $provider->check($id, $action) : 'err_bulk_gone';
            if ($reason !== null) {
                $out->refused[] = (object)['item' => $label, 'reason' => get_string($reason, 'mod_contribution')];
                continue;
            }
            try {
                $provider->run($id, $action, $params);
                $out->done++;
            } catch (refused $e) {
                $out->refused[] = (object)['item' => $label, 'reason' => $e->getMessage()];
            }
        }
        return $out;
    }
}
