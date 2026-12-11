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

namespace mod_contribution\local;

use calendar_event;
use context_module;
use mod_contribution\local\participation\dates;
use mod_contribution\local\participation\status;
use mod_contribution\local\round\lifecycle;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * The rounds in Moodle's calendar and timeline (Section 15.3): per round an opening, a due date and a cut-off. The due
 * date is an action event, so the timeline block shows it with "Rate your team" until the person has submitted; the
 * opening and the cut-off are standard events. A student or a team with an override (SPEC 22.3 (d)) gets their own
 * opening, due date and cut-off instead (user and group override events, as mod_quiz and mod_assign make them).
 *
 * Moodle keeps one event per activity, event type and priority for a user, so each round's events carry the round in
 * their type ("due12" for round 12, DECISIONS M7-02): otherwise one person's extension in one round would hide the due
 * dates of every other round from them. A round shows in the calendar once it is enabled and no longer a draft; a round
 * that opens after another round or at an assignment's due date shows its opening only once it has opened.
 *
 * refresh() brings an activity's events in step with its rounds: called when a round is saved, opened, closed, opened
 * again or deleted, when an extension is decided, when the activity is saved or restored, and by
 * contribution_refresh_events() (core's refresh task). Events that did not change are left as they are.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class calendar {
    /** @var string The opening of a round. */
    const OPEN = 'open';
    /** @var string The due date of a round: the action event. */
    const DUE = 'due';
    /** @var string The cut-off of a round. */
    const CUTOFF = 'cutoff';
    /** @var string[] The kinds of event of a round. */
    const KINDS = [self::OPEN, self::DUE, self::CUTOFF];
    /** @var int The priority of a team's extension: after a person's own (CALENDAR_EVENT_USER_OVERRIDE_PRIORITY, 0). */
    const GROUP_PRIORITY = 1;

    /**
     * The event type of one kind of event of a round.
     *
     * @param string $kind One of KINDS.
     * @param int $roundid The round.
     * @return string
     */
    public static function eventtype(string $kind, int $roundid): string {
        return $kind . $roundid;
    }

    /**
     * The kind and round of an event type, or null when it is not one of a round.
     *
     * @param string $eventtype The event type.
     * @return array|null [kind, roundid]
     */
    public static function parse(string $eventtype): ?array {
        if (!preg_match('~^(open|due|cutoff)([0-9]+)$~', $eventtype, $m)) {
            return null;
        }
        return [$m[1], (int)$m[2]];
    }

    /**
     * Whether a round shows in the calendar: enabled and no longer a draft.
     *
     * @param stdClass $round The round.
     * @return bool
     */
    public static function shows(stdClass $round): bool {
        return !empty($round->enabled) && $round->status !== lifecycle::DRAFT && (int)$round->timedue > 0;
    }

    /**
     * The events an activity should have: key (event type, user, group) => event data.
     *
     * @param stdClass $contribution The activity.
     * @param \stdClass|\cm_info $cm The course module.
     * @return array
     */
    public static function wanted(stdClass $contribution, $cm): array {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/calendar/lib.php');
        $out = [];
        $course = (int)$contribution->course;
        $visible = (int)$cm->visible;
        foreach (round_manager::get_rounds((int)$contribution->id) as $round) {
            if (!self::shows($round)) {
                continue;
            }
            $base = (object)['contribution' => $contribution, 'round' => $round, 'visible' => $visible,
                'a' => (object)['round' => format_string($round->name), 'activity' => format_string($contribution->name)]];
            $everyone = ['courseid' => $course, 'groupid' => 0, 'userid' => 0, 'priority' => null];
            $opened = in_array($round->status, completion_rules::OPENED, true);
            if ((int)$round->timeopen > 0 && ($round->opentrigger === 'date' || $opened)) {
                $out[] = self::event($base, self::OPEN, (int)$round->timeopen, $everyone);
            }
            $out[] = self::event($base, self::DUE, (int)$round->timedue, $everyone);
            if ((int)$round->timecutoff > (int)$round->timedue) {
                $out[] = self::event($base, self::CUTOFF, (int)$round->timecutoff, $everyone);
            }
            // Own dates (SPEC 22.3 (d)): a student's or a team's overrides and the approved extension or request for more
            // time that decides for them (R103-22), as user and group events (as quiz makes them), each carrying the
            // effective dates of that student or team.
            $overrides = participation\date_overrides::for_round($round);
            $grants = [];
            foreach (
                $DB->get_records(
                    'contribution_excusal',
                    ['roundid' => $round->id, 'status' => participation\excusals::APPROVED],
                    'timedecided ASC, id ASC'
                ) as $row
            ) {
                // The one decided last decides, as participation\dates reads them.
                $grants[$row->userid ? 'u' . (int)$row->userid : 'g' . (int)$row->groupid] = $row;
            }
            $grants = array_filter($grants, fn($row) => $row->kind === participation\excusals::EXTENSION);
            $targets = [];
            foreach ($overrides as $row) {
                $targets[(int)$row->userid ? 'u' . (int)$row->userid : 'g' . (int)$row->groupid] = $row;
            }
            foreach (array_keys($grants) as $key) {
                $targets[$key] = $targets[$key] ?? null;
            }
            foreach ($targets as $key => $row) {
                $id = (int)substr($key, 1);
                if ($key[0] === 'u') {
                    $own = dates::for_user($round, $id);
                    $who = ['courseid' => 0, 'groupid' => 0, 'userid' => $id, 'priority' => CALENDAR_EVENT_USER_OVERRIDE_PRIORITY];
                } else {
                    $eff = participation\date_overrides::effective($row ? [$row] : [], 0, [$id]);
                    $own = (object)['open' => $eff->timeopen ?? (int)$round->timeopen,
                        'due' => $eff->timedue ?? (int)$round->timedue];
                    $own->cutoff = max($eff->timecutoff ?? (int)$round->timecutoff, $own->due);
                    if (isset($grants[$key])) {
                        $own->due = max($own->due, (int)($grants[$key]->newdue ?? 0));
                        $own->cutoff = max($own->cutoff, (int)($grants[$key]->newcutoff ?? 0), $own->due);
                    }
                    $who = ['courseid' => $course, 'groupid' => $id, 'userid' => 0, 'priority' => self::GROUP_PRIORITY];
                }
                $ownopening = $row && $row->timeopen !== null;
                if ((int)$own->open > 0 && ($round->opentrigger === 'date' || $opened || $ownopening)) {
                    $out[] = self::event($base, self::OPEN, (int)$own->open, $who);
                }
                $out[] = self::event($base, self::DUE, (int)$own->due, $who);
                // Their own cut-off when it differs from their due date, or when the round's own shows (it must not show
                // to them in place of theirs).
                if ((int)$own->cutoff > (int)$own->due || (int)$round->timecutoff > (int)$round->timedue) {
                    $out[] = self::event($base, self::CUTOFF, (int)$own->cutoff, $who);
                }
            }
        }
        $keyed = [];
        foreach ($out as $event) {
            $keyed[self::key($event)] = $event;
        }
        return $keyed;
    }

    /**
     * The data of one event.
     *
     * @param stdClass $base {contribution, round, visible (the activity's), a (the round's and activity's names)}.
     * @param string $kind One of KINDS.
     * @param int $time When.
     * @param array $who {courseid (0 for a person's own event), groupid (a team's own event, or 0), userid (a person's own
     *     event, or 0), priority (null for the round's event; an extension's priority)}.
     * @return stdClass
     */
    protected static function event(stdClass $base, string $kind, int $time, array $who): stdClass {
        return (object)[
            'name' => get_string('calendar_' . $kind, 'mod_contribution', $base->a),
            'description' => '',
            'format' => FORMAT_HTML,
            'courseid' => (int)$who['courseid'],
            'groupid' => (int)$who['groupid'],
            'userid' => (int)$who['userid'],
            'modulename' => 'contribution',
            'instance' => (int)$base->contribution->id,
            'eventtype' => self::eventtype($kind, (int)$base->round->id),
            'type' => $kind === self::DUE ? CALENDAR_EVENT_TYPE_ACTION : CALENDAR_EVENT_TYPE_STANDARD,
            'timestart' => $time,
            'timeduration' => 0,
            'timesort' => $time,
            'visible' => (int)$base->visible,
            'priority' => $who['priority'],
        ];
    }

    /**
     * The key of an event: its type, the person of a person's own event (0 otherwise) and the team of a team's own event
     * (0 otherwise). Core stores whoever made an event as its userid when it names none (calendar_event::create()), so
     * the userid counts only for a person's own event, the one with the user override priority (gate run 1, M7-G6).
     *
     * @param stdClass $event The event (a row of the event table, or wanted()'s data).
     * @return string
     */
    protected static function key(stdClass $event): string {
        $priority = $event->priority ?? null;
        $own = $priority !== null && $priority !== '' && (int)$priority === CALENDAR_EVENT_USER_OVERRIDE_PRIORITY;
        return $event->eventtype . '/' . ($own ? (int)$event->userid : 0) . '/' . (int)$event->groupid;
    }

    /**
     * Brings an activity's events in step with its rounds: new ones made, changed ones updated, others deleted. Only the
     * rounds' events (those parse() reads) are managed here; any other event of the activity, such as core's
     * "Expect completed on" of the completion, is left alone (QA-05).
     *
     * @param stdClass $contribution The activity.
     * @return stdClass {created, updated, deleted}
     */
    public static function refresh(stdClass $contribution): stdClass {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/calendar/lib.php');
        $out = (object)['created' => 0, 'updated' => 0, 'deleted' => 0];
        $contribution = $DB->get_record('contribution', ['id' => $contribution->id]);
        if (!$contribution) {
            return $out;
        }
        $cm = get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course);
        $wanted = $cm ? self::wanted($contribution, $cm) : [];
        $existing = $DB->get_records('event', ['modulename' => 'contribution', 'instance' => $contribution->id]);
        foreach ($existing as $row) {
            if (!self::parse((string)$row->eventtype)) {
                // Not a round's: core's own (the completion's "Expect completed on"), left alone (QA-05).
                continue;
            }
            $key = self::key($row);
            if (!isset($wanted[$key])) {
                calendar_event::load($row)->delete();
                $out->deleted++;
                continue;
            }
            $event = $wanted[$key];
            unset($wanted[$key]);
            $same = true;
            foreach (['name', 'courseid', 'timestart', 'timesort', 'visible', 'type', 'priority'] as $field) {
                if ((string)$row->$field !== (string)$event->$field) {
                    $same = false;
                }
            }
            if (!$same) {
                $event->id = $row->id;
                calendar_event::load($row)->update($event, false);
                $out->updated++;
            }
        }
        foreach ($wanted as $event) {
            calendar_event::create($event, false);
            $out->created++;
        }
        return $out;
    }

    /**
     * The action of a round's due date for one person (core_calendar_provide_event_action): "Rate your team" while the
     * person may rate and has not submitted, shown but not yet actionable before the round opens to a member of its
     * teams; nothing for anyone else (a teacher, someone excused, someone who submitted, someone past their cut-off), so
     * the event leaves their timeline. Core's "Expect completed on" event of the completion gets "View" while the person
     * reaches the activity and has not completed it, as core's activities give it (QA-05).
     *
     * @param calendar_event $event The event.
     * @param \core_calendar\action_factory $factory Core's factory.
     * @param int $userid The person.
     * @return \core_calendar\local\event\entities\action_interface|null
     */
    public static function action(calendar_event $event, \core_calendar\action_factory $factory, int $userid) {
        global $DB;
        if ((string)$event->eventtype === \core_completion\api::COMPLETION_EVENT_TYPE_DATE_COMPLETION_EXPECTED) {
            return self::completion_action($event, $factory, $userid);
        }
        $parsed = self::parse((string)$event->eventtype);
        if (!$parsed || $parsed[0] !== self::DUE) {
            return null;
        }
        $contribution = $DB->get_record('contribution', ['id' => $event->instance]);
        $round = $contribution ? $DB->get_record('contribution_round', ['id' => $parsed[1],
            'contributionid' => $contribution->id]) : null;
        $cm = $contribution ? get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course) : null;
        if (!$round || !$cm) {
            return null;
        }
        $context = context_module::instance($cm->id);
        if (!has_capability('mod/contribution:rate', $context, $userid) || !features::reaches_activity($cm, $userid)) {
            return null;
        }
        $name = get_string('calendar_rate', 'mod_contribution');
        $url = new \moodle_url('/mod/contribution/rate.php', ['id' => $cm->id, 'roundid' => $round->id]);
        if ($round->status === lifecycle::SCHEDULED) {
            return dates::group_of($round, $userid) !== null ? $factory->create_instance($name, $url, 1, false) : null;
        }
        $dates = dates::for_user($round, $userid);
        if ($dates->excused) {
            return null;
        }
        $stored = (string)$DB->get_field('contribution_submission', 'status', ['roundid' => $round->id, 'raterid' => $userid]);
        if (in_array($stored, status::SUBMITTEDLIKE, true)) {
            return null;
        }
        return features::can('rate', $contribution, $cm, $context, $userid, $round)
            ? $factory->create_instance($name, $url, 1, true) : null;
    }

    /**
     * The action of core's "Expect completed on" event (QA-05): "View" to the activity while the person reaches it and
     * their completion of it is incomplete; nothing otherwise, as mod_page gives it.
     *
     * @param calendar_event $event The event.
     * @param \core_calendar\action_factory $factory Core's factory.
     * @param int $userid The person.
     * @return \core_calendar\local\event\entities\action_interface|null
     */
    protected static function completion_action(calendar_event $event, \core_calendar\action_factory $factory, int $userid) {
        global $CFG, $DB;
        require_once($CFG->libdir . '/completionlib.php');
        $contribution = $DB->get_record('contribution', ['id' => $event->instance]);
        $cm = $contribution ? get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course) : null;
        if (!$cm || !features::reaches_activity($cm, $userid)) {
            return null;
        }
        $completion = new \completion_info(get_course((int)$cm->course));
        $data = $completion->get_data($cm, false, $userid);
        if ((int)$data->completionstate !== COMPLETION_INCOMPLETE) {
            return null;
        }
        return $factory->create_instance(
            get_string('view'),
            new \moodle_url('/mod/contribution/view.php', ['id' => $cm->id]),
            1,
            true
        );
    }

    /**
     * Whether a round's event shows to a person (core_calendar_is_event_visible): to the teachers who see the rounds,
     * and to the people of the round (its teams before it opens, its raters once it has).
     *
     * @param calendar_event $event The event.
     * @param int $userid The person.
     * @return bool
     */
    public static function visible(calendar_event $event, int $userid): bool {
        global $DB;
        $parsed = self::parse((string)$event->eventtype);
        if (!$parsed) {
            return true;
        }
        $contribution = $DB->get_record('contribution', ['id' => $event->instance]);
        $round = $contribution ? $DB->get_record('contribution_round', ['id' => $parsed[1],
            'contributionid' => $contribution->id]) : null;
        $cm = $contribution ? get_coursemodule_from_instance('contribution', $contribution->id, $contribution->course) : null;
        if (!$round || !$cm) {
            return false;
        }
        $context = context_module::instance($cm->id);
        if (has_any_capability(['mod/contribution:managerounds', 'mod/contribution:viewreports'], $context, $userid)) {
            return true;
        }
        if (!has_capability('mod/contribution:rate', $context, $userid)) {
            return false;
        }
        if (!lifecycle::is_locked($round)) {
            return dates::group_of($round, $userid) !== null;
        }
        return features::rates_in($round, $userid);
    }

    /**
     * The round a person's activity dates show (Section 15.3, "the next active round"): a round they may rate in now
     * (open, or finished with their own extended cut-off to come), the one due first; else the round to open next.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person (0 for the round's own dates).
     * @param int|null $now The time.
     * @return stdClass|null
     */
    public static function next_round(stdClass $contribution, int $userid, ?int $now = null): ?stdClass {
        $now = $now ?? time();
        $active = [];
        $coming = [];
        foreach (round_manager::get_rounds((int)$contribution->id) as $round) {
            if (!self::shows($round)) {
                continue;
            }
            if ($round->status === lifecycle::SCHEDULED) {
                $coming[] = $round;
                continue;
            }
            $own = $userid ? dates::for_user($round, $userid) : dates::for_round($round)[0];
            if (dates::rating_open($round, $own, $now)) {
                $round->owndue = (int)$own->due;
                $active[] = $round;
            }
        }
        usort($active, fn($x, $y) => [$x->owndue, $x->sortorder] <=> [$y->owndue, $y->sortorder]);
        if ($active) {
            return $active[0];
        }
        usort($coming, fn($x, $y) => [(int)$x->timeopen, $x->sortorder] <=> [(int)$y->timeopen, $y->sortorder]);
        return $coming[0] ?? null;
    }
}
