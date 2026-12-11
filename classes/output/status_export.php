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

use moodle_url;
use stdClass;

/**
 * Turns the chips and next steps of local\status into template data: core badge classes (the same
 * on Moodle 4.5 and 5.x, as core's own templates use them) and the page an action leads to.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class status_export {
    /** @var string[] Badge classes by chip style: background and a readable text colour, as core uses them. */
    const BADGES = [
        'success' => 'bg-success text-white',
        'danger' => 'bg-danger text-white',
        'warning' => 'bg-warning text-dark',
        'info' => 'bg-info text-white',
        'dark' => 'bg-dark text-white',
        'primary' => 'bg-primary text-white',
        'secondary' => 'bg-secondary text-dark',
    ];

    /**
     * Chips for the template mod_contribution/chips.
     *
     * @param stdClass[] $chips From local\status.
     * @return array Items {key, value, label, badgeclass}.
     */
    public static function chips(array $chips): array {
        return array_map(fn(stdClass $chip) => [
            'key' => $chip->key,
            'value' => $chip->value,
            'label' => $chip->label,
            'badgeclass' => self::BADGES[$chip->style] ?? self::BADGES['secondary'],
        ], $chips);
    }

    /**
     * A next step for the template mod_contribution/next_step: its text, and the button that takes
     * it (a link to the page where the step is done; changes are confirmed there and sent by POST).
     *
     * @param stdClass|null $next From local\status.
     * @param int $cmid The course module.
     * @param bool $editinpage True on the rounds page, where "edit" opens the round dialogue in place.
     * @return array|null {key, text, hasbutton, url, editroundid, roundname}; the button's label is the text
     */
    public static function next(?stdClass $next, int $cmid, bool $editinpage = false): ?array {
        if (!$next) {
            return null;
        }
        $roundid = (int)$next->roundid;
        $rounds = new moodle_url('/mod/contribution/view.php', ['id' => $cmid, 'action' => 'rounds']);
        $url = null;
        switch ($next->action) {
            case 'settings':
                $url = new moodle_url('/course/modedit.php', ['update' => $cmid]);
                break;
            case 'rounds':
                $url = $rounds;
                break;
            case 'edit':
                $url = $rounds;
                break;
            case 'preview':
            case 'progress':
                // The allocation page: the pairs before opening; while the round runs, each person's progress with
                // "Remind pending now" (M51-D15).
                $url = new moodle_url('/mod/contribution/allocation.php', ['id' => $cmid, 'roundid' => $roundid]);
                break;
            case 'review':
                // The flagged results not yet reviewed, before the release (M51-D15).
                $url = new moodle_url('/mod/contribution/review.php', ['id' => $cmid, 'flagged' => 1]);
                break;
            case 'moderation':
                // The comments with marked words nobody looked at (M6-D3).
                $url = new moodle_url('/mod/contribution/moderation.php', ['id' => $cmid,
                    'state' => \mod_contribution\local\moderation\queue::TOLOOK]);
                break;
            case 'flags':
                // The round's open integrity flags (Section 11, M6-D3).
                $url = new moodle_url('/mod/contribution/flags.php', ['id' => $cmid, 'status' => 'open', 'roundid' => $roundid]);
                break;
            case 'teamgrades':
                // The team grades typed in the activity (RB-12: a route to enter marks).
                $url = new moodle_url('/mod/contribution/results.php', ['id' => $cmid, 'do' => 'teamgrades']);
                break;
            case 'changes':
                $url = new moodle_url('/mod/contribution/allocation.php', ['id' => $cmid, 'roundid' => $roundid], 'changes');
                break;
            case 'open':
            case 'close':
                $url = new moodle_url($rounds, ['do' => $next->action, 'roundid' => $roundid]);
                break;
            case 'rate':
                $url = new moodle_url('/mod/contribution/rate.php', ['id' => $cmid, 'roundid' => $roundid]);
                break;
            case 'statement':
                $url = new moodle_url('/mod/contribution/statement.php', ['id' => $cmid]);
                break;
            case 'results':
                $url = new moodle_url('/mod/contribution/results.php', ['id' => $cmid] + ($roundid ? ['roundid' => $roundid] : []));
                break;
            case 'release':
                $url = new moodle_url('/mod/contribution/results.php', ['id' => $cmid, 'roundid' => $roundid, 'do' => 'release']);
                break;
            case 'releasefinal':
                $url = new moodle_url('/mod/contribution/results.php', ['id' => $cmid, 'do' => 'release']);
                break;
        }
        $editroundid = $next->action === 'edit' && $editinpage ? $roundid : 0;
        return [
            'key' => $next->key,
            'text' => $next->text,
            'hasbutton' => $url !== null,
            'url' => $url ? $url->out(false) : null,
            'editroundid' => $editroundid,
            'roundname' => (string)($next->roundname ?? ''),
        ];
    }
}
