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

use mod_contribution\local\features;
use mod_contribution\local\refused;
use mod_contribution\local\review\adjudication;
use mod_contribution\local\review\details;
use mod_contribution\local\review\flags;
use mod_contribution\local\review\overrides;

/**
 * Review of the results from the command line (cli/review.php): the flagged results, one person's result with the
 * ratings received and the record, and every change of the review page (adjust the factor, set the grade, leave a
 * rating out or count it again, take an override away, mark as reviewed, adjudicate, reopen), each with --reason where
 * the page asks for one.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review extends command {
    /**
     * The command's name.
     *
     * @return string
     */
    public function get_name(): string {
        return 'review';
    }

    /**
     * The actions and their options.
     *
     * @return array
     */
    public function get_actions(): array {
        return [
            'list' => ['cmid!', 'all'],
            'show' => ['cmid!', 'userid!'],
            'factor' => ['cmid!', 'userid!', 'value!', 'reason!'],
            'grade' => ['cmid!', 'userid!', 'value!', 'reason!'],
            'exclude' => ['cmid!', 'userid!', 'roundid!', 'raterid!', 'reason!'],
            'include' => ['cmid!', 'userid!', 'roundid!', 'raterid!', 'reason!'],
            'remove' => ['cmid!', 'userid!', 'target!', 'reason!'],
            'reviewed' => ['cmid!', 'userid', 'reason'],
            'adjudicate' => ['cmid!', 'userid', 'reason'],
            'reopen' => ['cmid!', 'userid!', 'reason!'],
        ];
    }

    /**
     * The capabilities the operator must hold for an action: those the action asks of --asuser.
     *
     * @param string $action The action.
     * @return string[]
     */
    public function operator_capabilities(string $action): array {
        $feature = ['list' => 'review', 'show' => 'review_person', 'reviewed' => 'mark_reviewed',
            'adjudicate' => 'adjudicate', 'reopen' => 'reopen_adjudicated'][$action] ?? 'override';
        return \mod_contribution\local\features::CAPABILITIES[$feature];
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
        $allowed = $this->allowed($cm);
        $actor = (int)$this->user->id;
        $userid = (int)($options['userid'] ?? 0);
        $reason = (string)($options['reason'] ?? '');
        $feature = ['list' => 'review', 'show' => 'review_person', 'reviewed' => 'mark_reviewed',
            'adjudicate' => 'adjudicate', 'reopen' => 'reopen_adjudicated'][$action] ?? 'override';
        features::require_feature($feature, $contribution, $cm, $context, $actor, null, $feature === 'review' ? 0 : $userid);
        switch ($action) {
            case 'list':
                return self::listed($contribution, empty($options['all']), $allowed);
            case 'show':
                return self::shown($contribution, $userid);
            case 'factor':
                $row = overrides::set_factor(
                    $contribution,
                    $userid,
                    (float)unformat_float((string)$options['value']),
                    $reason,
                    $actor,
                    $allowed
                );
                return self::row($row);
            case 'grade':
                $row = overrides::set_grade(
                    $contribution,
                    $userid,
                    (float)unformat_float((string)$options['value']),
                    $reason,
                    $actor,
                    $allowed
                );
                return self::row($row);
            case 'exclude':
            case 'include':
                $row = overrides::exclude_rating(
                    $contribution,
                    $userid,
                    (int)$options['roundid'],
                    (int)$options['raterid'],
                    $action === 'exclude',
                    $reason,
                    $actor,
                    $allowed
                );
                return self::row($row, $contribution);
            case 'remove':
                $target = (string)$options['target'];
                if (!in_array($target, [overrides::FACTOR, overrides::GRADE], true)) {
                    throw new refused('err_cli_value', 'target');
                }
                return self::row(overrides::remove($contribution, $userid, $target, $reason, $actor, $allowed));
            case 'reviewed':
                return ['marked' => overrides::mark_reviewed($contribution, $userid, $reason, $actor, $allowed)];
            case 'adjudicate':
                return ['adjudicated' => adjudication::adjudicate($contribution, $userid, $reason, $actor, $allowed)];
            case 'reopen':
                return self::row(adjudication::reopen($contribution, $userid, $reason, $actor, $allowed));
        }
        return null;
    }

    /**
     * A row of the record in plain values; without the rater in a round hidden from the teachers too, as on the page.
     *
     * @param \stdClass $row The row.
     * @param \stdClass|null $contribution The activity, for a row that can name a rater.
     * @return array
     */
    protected static function row(\stdClass $row, ?\stdClass $contribution = null): array {
        $round = $contribution && $row->targetref !== null && (int)$row->roundid
            ? \mod_contribution\local\round\round_manager::get_round((int)$contribution->id, (int)$row->roundid) : null;
        $named = $row->targetref !== null && !($round && \mod_contribution\local\review\itemised::hidden($round));
        return ['id' => (int)$row->id, 'userid' => (int)$row->userid, 'target' => (string)$row->target,
            'roundid' => (int)$row->roundid, 'raterid' => $named ? (int)$row->targetref : null,
            'before' => $row->oldvalue, 'after' => $row->newvalue, 'status' => (string)$row->status];
    }

    /**
     * The activity's results with their review flags and overrides: only those flagged or overridden, or everyone's.
     *
     * @param \stdClass $contribution The activity.
     * @param bool $flaggedonly True for the flagged and overridden only.
     * @param int[]|null $allowed The caller's groups when limited to them, or null.
     * @return array
     */
    public static function listed(\stdClass $contribution, bool $flaggedonly, ?array $allowed): array {
        $stored = calculate::stored($contribution, 0, $allowed);
        $effective = overrides::effective($contribution);
        $overridden = flags::gradebook_overrides($contribution);
        $out = [];
        foreach ($stored['results'] as $result) {
            $userid = (int)$result['userid'];
            $review = flags::review_flags($result['flags'], array_key_exists($userid, $overridden));
            $count = $effective[$userid]->count ?? 0;
            if ($flaggedonly && !$review && !$count) {
                continue;
            }
            $out[] = ['userid' => $userid, 'name' => $result['name'], 'factor' => $result['factor'], 'grade' => $result['grade'],
                'state' => $result['state'], 'flags' => implode(', ', $review), 'overrides' => $count];
        }
        return ['results' => $out];
    }

    /**
     * One person's result: the figures, the review flags, the ratings received and the record.
     *
     * @param \stdClass $contribution The activity.
     * @param int $userid The person.
     * @return array
     */
    public static function shown(\stdClass $contribution, int $userid): array {
        $final = overrides::final_result($contribution, $userid);
        if (!$final) {
            throw new refused('err_review_noresult');
        }
        $number = fn($v) => $v === null ? null : format_float((float)$v, 2);
        $rounds = [];
        foreach (details::for_person($contribution, $userid) as $roundid => $detail) {
            $ratings = [];
            // In a round anonymous to everyone the rater's id is left out, as on the page.
            $anonymous = $detail->round->anonymity === 'anon_all';
            foreach ($detail->ratings as $rating) {
                $ratings[] = ['raterid' => $anonymous ? null : $rating->raterid, 'rater' => $rating->label,
                    'relative' => $number($rating->rel), 'excluded' => $rating->excluded]
                    // What the rater wrote when asked why, as on the page.
                    + ($rating->lines ? ['wrote' => $rating->lines] : []);
            }
            $rounds[] = ['roundid' => $roundid, 'round' => format_string($detail->round->name),
                'factor' => $number($detail->factor),
                'raters' => (int)$detail->nraters, 'realraters' => (int)$detail->nreal, 'ratings' => $ratings]
                + ($detail->lines ? ['wrote' => $detail->lines] : [])
                // Hidden from the teachers too: no rating one by one, and what was written once two are in.
                + ($detail->apart ? ['onlyresult' => details::only_result($detail)] : [])
                + ($detail->waits !== null ? ['waits' => $detail->waits] : []);
        }
        $waits = \mod_contribution\local\review\itemised::reader($open = details::still_open($contribution, $userid));
        foreach ($open as $roundid => $round) {
            $rounds[] = ['roundid' => $roundid, 'round' => format_string($round->name), 'waits' => $waits($roundid, $userid)];
        }
        $record = [];
        foreach (overrides::history($contribution, $userid) as $row) {
            $record[] = self::row($row, $contribution) + ['reason' => (string)$row->reason, 'by' => (int)$row->decidedby,
                'time' => userdate($row->timecreated)];
        }
        $overridden = flags::gradebook_overrides($contribution, [$userid]);
        return ['userid' => $userid, 'state' => (string)$final->state, 'factorworkedout' => $number($final->rawscore),
            'factor' => $number($final->factor), 'teamgrade' => $number($final->teamgrade),
            'gradebeforepenalties' => $number($final->rawgrade), 'grade' => $number($final->grade),
            'flags' => implode(', ', flags::review_flags($final->flags, array_key_exists($userid, $overridden))),
            'pending' => $final->pending ?? null, 'rounds' => $rounds, 'record' => $record];
    }
}
