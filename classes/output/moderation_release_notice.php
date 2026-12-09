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

use mod_contribution\local\moderation\comments;
use mod_contribution\local\moderation\queue;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * The comments a release's confirmation names (the owner's M6-D3, as M5.1-23 names the flagged results nobody
 * reviewed): the comments with marked words that wait for a look, which the release shows to the people rated as
 * written. Release is never blocked by them: each is linked to its place in the moderation queue (the list "To look
 * at" of its round and team, at the page and the element of the comment, named by its key and never by its rating id),
 * and a fault while the comments are read only leaves the notice out.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class moderation_release_notice {
    /**
     * The notice of a release's confirmation (results.php?do=release), or null when no comment waits for a look: of
     * the round released, or with one final release of every finished round not released yet. The teacher who
     * releases sees every group, so every team's comments count. It never throws: a release is never held back by its
     * notice.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param stdClass|null $round The round of a round's release, or null for the activity's release.
     * @return string|null HTML.
     */
    public static function notice(stdClass $contribution, $cm, ?stdClass $round = null): ?string {
        try {
            return self::build($contribution, $cm, $round);
        } catch (\Throwable $e) {
            debugging('The release notice of the comments to look at failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
    }

    /**
     * The notice, built.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param stdClass|null $round The round of a round's release, or null for the activity's release.
     * @return string|null HTML.
     */
    protected static function build(stdClass $contribution, $cm, ?stdClass $round): ?string {
        global $DB;
        $waiting = queue::marked_waiting($contribution, null, queue::release_rounds($contribution, $round));
        if (!$waiting) {
            return null;
        }
        $context = \context_module::instance((int)$cm->id);
        $rounds = round_manager::get_rounds((int)$contribution->id);
        $people = $DB->get_records_list(
            'user',
            'id',
            array_values(array_unique(array_map(fn($c) => (int)$c->rateeid, $waiting))),
            '',
            'id, ' . implode(', ', \core_user\fields::get_name_fields())
        );
        $groupids = array_values(array_unique(array_filter(array_map(fn($c) => (int)$c->groupid, $waiting))));
        $teams = $groupids ? $DB->get_records_list('groups', 'id', $groupids, '', 'id, name') : [];
        $links = [];
        $placed = [];
        foreach ($waiting as $comment) {
            $team = isset($teams[$comment->groupid]) ? (string)$teams[$comment->groupid]->name : '-';
            $a = (object)[
                'about' => isset($people[$comment->rateeid]) ? s(fullname($people[$comment->rateeid])) : '-',
                'round' => format_string($rounds[$comment->roundid]->name ?? '-', true, ['context' => $context]),
                'team' => format_string($team, true, ['context' => $context]),
            ];
            // The list "To look at" of the comment's round and team holds exactly these comments, in this order.
            $list = $comment->roundid . ':' . $comment->groupid;
            $placed[$list] = ($placed[$list] ?? -1) + 1;
            $url = moderation_page::url(
                $cm,
                ['roundid' => (int)$comment->roundid, 'groupid' => (int)$comment->groupid, 'state' => queue::TOLOOK],
                intdiv($placed[$list], queue::PERPAGE)
            );
            $url->set_anchor('mod_contribution-comment-' . comments::key($comment));
            $links[] = \html_writer::link($url, get_string('moderation_release_item', 'mod_contribution', $a));
        }
        $key = count($links) === 1 ? 'moderation_release_waiting_one' : 'moderation_release_waiting';
        return get_string($key, 'mod_contribution', count($links)) . \html_writer::alist($links);
    }
}
