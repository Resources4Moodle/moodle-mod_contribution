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

namespace mod_contribution\courseformat;

use core_calendar\output\humandate;
use core_courseformat\local\overview\overviewitem;
use core\output\action_link;
use core\output\local\properties\button;
use core\output\local\properties\text_align;
use core\url;
use mod_contribution\local\calendar;
use mod_contribution\local\features;
use mod_contribution\local\round\lifecycle;
use stdClass;

/**
 * The activity on the course's "Activities" page of Moodle 5.0 and later (QA-14), as mod_workshop gives its own: the
 * due date and the round of the next round the viewer has (local\calendar::next_round(): a rater's own date with an
 * extension, the round's date for a teacher), and an action the feature map allows: "View" for someone who sees the
 * rounds, "Rate" for someone who can rate in an open round now. The grades and the completion are core's.
 *
 * Moodle 4.5 has no such page and no base class: nothing there loads this class. It has no constructor of its own
 * (Moodle 5.3 builds it through dependency injection); everything is worked out from the base's course module,
 * course and context and the current user.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class overview extends \core_courseformat\activityoverviewbase {
    /** @var stdClass|null|false The round the viewer's dates show (false until worked out). */
    private $nextround = false;

    /**
     * The activity's record.
     *
     * @return stdClass
     */
    private function contribution(): stdClass {
        return $this->cm->get_instance_record();
    }

    /**
     * Whether the current user sees the activity's rounds (a teacher).
     *
     * @return bool
     */
    private function sees_rounds(): bool {
        global $USER;
        return features::can('rounds', $this->contribution(), $this->cm, $this->context, (int)$USER->id);
    }

    /**
     * The round the viewer's dates show: a teacher's the round's own, a rater's their own (calendar::next_round()).
     *
     * @return stdClass|null
     */
    private function round(): ?stdClass {
        global $USER;
        if ($this->nextround === false) {
            $userid = $this->sees_rounds() ? 0 : (int)$USER->id;
            $this->nextround = calendar::next_round($this->contribution(), $userid);
        }
        return $this->nextround;
    }

    /**
     * The due date of the viewer's next round, as core shows dates there; a dash when there is none.
     *
     * @return overviewitem|null
     */
    #[\Override]
    public function get_due_date_overview(): ?overviewitem {
        $round = $this->round();
        $due = $round ? (int)($round->owndue ?? $round->timedue) : 0;
        if (!$due) {
            return new overviewitem(name: get_string('overview_due', 'mod_contribution'), value: null, content: '-');
        }
        return new overviewitem(
            name: get_string('overview_due', 'mod_contribution'),
            value: $due,
            content: humandate::create_from_timestamp($due),
        );
    }

    /**
     * One item "Round": the name and the state in words of the viewer's next round; a dash when there is none.
     *
     * @return overviewitem[]
     */
    #[\Override]
    public function get_extra_overview_items(): array {
        $round = $this->round();
        $name = get_string('overview_round', 'mod_contribution');
        if (!$round) {
            return ['round' => new overviewitem(name: $name, value: null, content: '-')];
        }
        $a = (object)['round' => format_string($round->name, true, ['context' => $this->context]),
            'state' => get_string('status_' . $round->status, 'mod_contribution')];
        return ['round' => new overviewitem(
            name: $name,
            value: (string)$round->status,
            content: get_string('overview_roundstate', 'mod_contribution', $a),
        )];
    }

    /**
     * "View" for someone who sees the rounds, "Rate" for someone who can rate in an open round now, else nothing.
     *
     * @return overviewitem|null
     */
    #[\Override]
    public function get_actions_overview(): ?overviewitem {
        global $USER;
        $contribution = $this->contribution();
        $round = $this->round();
        if ($this->sees_rounds()) {
            $text = get_string('view');
            $link = new url('/mod/contribution/view.php', ['id' => $this->cm->id]);
        } else if (
            $round && $round->status === lifecycle::OPEN
                && features::can('rate', $contribution, $this->cm, $this->context, (int)$USER->id, $round)
        ) {
            $text = get_string('overview_rate', 'mod_contribution');
            $link = new url('/mod/contribution/rate.php', ['id' => $this->cm->id, 'roundid' => $round->id]);
        } else {
            return null;
        }
        return new overviewitem(
            name: get_string('actions'),
            value: $text,
            content: new action_link(url: $link, text: $text, attributes: ['class' => button::BODY_OUTLINE->classes()]),
            textalign: text_align::CENTER,
        );
    }
}
