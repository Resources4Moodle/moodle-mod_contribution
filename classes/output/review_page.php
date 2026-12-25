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
use mod_contribution\local\calculation\result_store;
use mod_contribution\local\features;
use mod_contribution\local\gradebook;
use mod_contribution\local\review\adjudication;
use mod_contribution\local\review\details;
use mod_contribution\local\review\flags;
use mod_contribution\local\review\itemised;
use mod_contribution\local\review\overrides;
use mod_contribution\reportbuilder\local\entities\result;
use moodle_url;
use stdClass;

/**
 * One person's result on the review page (review.php?userid=), rendered with the mod_contribution/review_page template:
 * the result and how it was worked out, the flags, the ratings received in every finished round (with an action to
 * leave one out or count it again), the overrides in effect, the record of every change, and the buttons of the changes
 * the viewer may make now (local\features).
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class review_page implements renderable, templatable {
    /** @var stdClass The activity. */
    protected $contribution;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var int The person. */
    protected $userid;

    /**
     * Sets up the page.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param \cm_info|stdClass $cm The course module.
     * @param int $userid The person whose result is shown.
     */
    public function __construct(stdClass $contribution, context_module $context, $cm, int $userid) {
        $this->contribution = $contribution;
        $this->context = $context;
        $this->cm = $cm;
        $this->userid = $userid;
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/review_page.
     */
    public function export_for_template(renderer_base $output): array {
        global $DB, $USER;
        $viewer = (int)$USER->id;
        $final = overrides::final_result($this->contribution, $this->userid);
        $person = \core_user::get_user($this->userid);
        $base = new moodle_url('/mod/contribution/review.php', ['id' => $this->cm->id, 'userid' => $this->userid]);
        $can = fn(string $feature) => features::can(
            $feature,
            $this->contribution,
            $this->cm,
            $this->context,
            $viewer,
            null,
            $this->userid
        );
        $entity = (new result())->configure(['result' => 'r', 'team' => 'g'], $this->context, $this->contribution);
        $team = $final && $final->groupid ? $DB->get_field('groups', 'name', ['id' => $final->groupid]) : false;
        $data = [
            'name' => $person ? fullname($person) : (string)$this->userid,
            'team' => $team !== false ? format_string($team, true, ['context' => $this->context])
                : get_string('noteam', 'mod_contribution'),
            'hasresult' => (bool)$final,
            'state' => $final ? get_string('resultstate_' . $final->state, 'mod_contribution') : '',
            'listurl' => (new moodle_url('/mod/contribution/review.php', ['id' => $this->cm->id]))->out(false),
        ];
        // The entries made on the person's own behalf from the command line, with their evidence.
        $entries = \mod_contribution\local\onbehalf\entries::class;
        $data['onbehalfentries'] = array_values(array_map(fn($row) => [
            'text' => $entries::mark_text($row, false),
            'state' => $entries::state_text($row),
            'evidence' => $entries::file_link($this->context, $entries::FILEAREA_EVIDENCE, (int)$row->id),
        ], $entries::for_student($this->contribution, $this->userid)));
        $data['onbehalfurl'] = (new moodle_url('/mod/contribution/onbehalf.php', ['id' => $this->cm->id]))->out(false);
        if (!$final) {
            return $data + ['flags' => [], 'hasflags' => false, 'facts' => [], 'lines' => [], 'notices' => [],
                'participation' => [], 'rounds' => [], 'hasrounds' => false, 'inforce' => [], 'hasinforce' => false,
                'history' => [], 'hashistory' => false, 'buttons' => [], 'hasbuttons' => false, 'proposals' => [],
                'hasproposals' => false];
        }

        $overridden = flags::gradebook_overrides($this->contribution, [$this->userid]);
        $data['flags'] = array_map(
            fn($f) => ['text' => result::flags($f)],
            flags::review_flags($final->flags, array_key_exists($this->userid, $overridden))
        );
        $data['hasflags'] = !empty($data['flags']);
        $data['facts'] = [
            ['label' => get_string('results_rawscore', 'mod_contribution'), 'value' => result::number($final->rawscore)],
            ['label' => get_string('results_factor', 'mod_contribution'), 'value' => result::number($final->factor)],
            ['label' => get_string('results_teamgrade', 'mod_contribution'), 'value' => result::number($final->teamgrade)],
            ['label' => get_string('results_rawgrade', 'mod_contribution'), 'value' => $entity->grade($final->rawgrade)],
            ['label' => get_string('results_grade', 'mod_contribution'), 'value' => $entity->grade($final->grade)],
        ];
        // The confidential nominations, for teachers only: the person's counts, and how often the raters of the
        // person's team said they would rather not say.
        $nominating = array_keys(array_filter(
            \mod_contribution\local\round\round_manager::get_rounds((int)$this->contribution->id),
            fn($r) => !empty($r->nominations) && !itemised::guards($r)
        ));
        if ($nominating) {
            $counts = \mod_contribution\local\rating\evidence::counts($nominating, [$this->userid])[$this->userid] ?? null;
            $abstained = \mod_contribution\local\rating\evidence::abstentions($nominating, (int)$final->groupid);
            $data['facts'][] = ['label' => get_string('review_nominations', 'mod_contribution'),
                'value' => get_string('review_nominations_value', 'mod_contribution', (object)[
                    'most' => (int)($counts->most ?? 0), 'next' => (int)($counts->next ?? 0),
                    'rathermost' => $abstained->most, 'rathernext' => $abstained->next])];
        }
        $data['lines'] = array_map(
            fn($l) => ['text' => $l],
            array_values(array_filter(explode("\n", gradebook::feedback($final, $this->contribution))))
        );

        // What the person's team is marked with: held back at release, a lead who gave everyone the same.
        $notices = \mod_contribution\local\review\team_marks::for_activity($this->contribution)[$this->userid] ?? [];
        if ($final->state === result_store::ADJUDICATED) {
            $notices[] = get_string(
                'review_isadjudicated',
                'mod_contribution',
                userdate(adjudication::time_adjudicated($this->contribution, $this->userid))
            );
            $pending = json_decode((string)($final->pending ?? ''), true);
            if (is_array($pending)) {
                $notices[] = get_string('review_pending', 'mod_contribution', (object)[
                    'grade' => $entity->grade($pending['grade'] ?? null),
                    'factor' => result::number($pending['factor'] ?? null),
                ]);
            }
        } else if ($final->state === result_store::RELEASED) {
            $ends = adjudication::window_ends($this->contribution, $final);
            if ($ends > time()) {
                $notices[] = get_string('review_window', 'mod_contribution', userdate($ends));
            }
        }
        if (array_key_exists($this->userid, $overridden)) {
            $notices[] = get_string('review_gradebookoverride', 'mod_contribution', $entity->grade($overridden[$this->userid]));
        }
        // How the person took part in each round: status, own dates, the quality check's reasons.
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $participation = [];
        foreach (\mod_contribution\local\round\round_manager::get_rounds((int)$this->contribution->id) as $round) {
            if (!\mod_contribution\local\round\lifecycle::is_locked($round)) {
                continue;
            }
            $info = \mod_contribution\local\participation\status::for_user($round, $this->userid);
            if (!$info || !$info->required) {
                continue;
            }
            $a = (object)['round' => format_string($round->name, true, ['context' => $this->context]),
                'status' => get_string('submission_' . $info->status, 'mod_contribution')];
            $text = get_string('review_participation', 'mod_contribution', $a);
            if (!empty($info->dates->overridden) || !empty($info->dates->granted)) {
                // The person's own dates of an override, earlier or later.
                $text .= ' ' . get_string('review_participation_owndates', 'mod_contribution', (object)[
                    'due' => userdate((int)$info->dates->due, $format), 'cutoff' => userdate((int)$info->dates->cutoff, $format)]);
            }
            if ($info->qualityflags) {
                // Why tells of their list, or which comments are theirs: not said where raters are hidden from the
                // teachers too.
                $text .= ' ' . (itemised::guards($round) ? get_string('review_participation_qualityhidden', 'mod_contribution')
                    : get_string(
                        'review_participation_quality',
                        'mod_contribution',
                        implode(' ', \mod_contribution\local\participation\quality::reasons($info->qualityflags))
                    ));
            }
            // A round the person missed as a rater: an extension or an excusal can be granted from here, by a teacher
            // who may grant them in the round (the excusal capabilities and rules as they are).
            $action = null;
            if (
                \mod_contribution\local\participation\status::counts_as_missed($info->status, $round)
                    && features::can('excusal_grant', $this->contribution, $this->cm, $this->context, (int)$USER->id, $round)
            ) {
                $action = ['label' => get_string('review_action_grantexcusal', 'mod_contribution'),
                    'url' => (new moodle_url('/mod/contribution/excusals.php', ['id' => $this->cm->id, 'do' => 'grant',
                        'roundid' => $round->id, 'userid' => $this->userid]))->out(false)];
            }
            $participation[] = ['text' => $text, 'action' => $action];
        }
        $data['notices'] = array_map(fn($n) => ['text' => $n], $notices);
        $data['participation'] = $participation;

        $canoverride = $can('override');
        $rounds = [];
        foreach (details::for_person($this->contribution, $this->userid) as $roundid => $detail) {
            $ratings = [];
            foreach ($detail->ratings as $rating) {
                $do = $rating->excluded ? 'include' : 'exclude';
                $ratings[] = [
                    'label' => $rating->label,
                    'rel' => result::number($rating->rel),
                    'justification' => $rating->justification,
                    'answers' => array_map(fn($a) => ['text' => $a], $rating->answers),
                    'lines' => array_map(fn($line) => ['text' => $line], $rating->lines),
                    'excluded' => $rating->excluded,
                    // The mark of an entry made on the rater's behalf, with the link to its page.
                    'onbehalf' => $rating->onbehalf,
                    'onbehalfurl' => $rating->onbehalf !== '' ? (new moodle_url(
                        '/mod/contribution/onbehalf.php',
                        ['id' => $this->cm->id]
                    ))->out(false) : '',
                    // The rater by their handle, never their id; a voided entry is left out by its own decision, which
                    // no review action undoes.
                    'action' => $canoverride && !$rating->voided ? ['label' => get_string(
                        'review_action_' . $do,
                        'mod_contribution'
                    ), 'url' => (new moodle_url($base, ['do' => $do, 'roundid' => $roundid,
                        'rater' => $rating->handle]))->out(false)] : null,
                ];
            }
            // What the round cannot hide from the person: their page shows no number of it, the grade still may tell.
            $type = \mod_contribution\local\round\round_manager::get_type((string)$detail->round->roundtype);
            $one = \mod_contribution\local\round\round_settings::rests_on_one($type, $detail->round);
            // Released counting silent raters towards the minimum: said, with the way to the stricter count.
            $older = \mod_contribution\local\calculation\stricter_count::offered($detail->round);
            // Nor from a teacher of a round that hides its raters from them too: said of the round, or below of this
            // person.
            $note = trim(($one ? get_string('review_unprotected', 'mod_contribution') : '') . ' '
                . ($detail->apart && !$detail->restsonone && ($one || $older)
                    ? get_string('review_unprotected_teachers', 'mod_contribution') : ''));
            $mayuse = $older && features::can(
                'stricter_count',
                $this->contribution,
                $this->cm,
                $this->context,
                (int)$USER->id,
                $detail->round
            );
            $rounds[] = ['name' => format_string($detail->round->name, true, ['context' => $this->context]),
                'factor' => result::number($detail->factor),
                'raters' => \mod_contribution\local\results\shield::raters_text((int)$detail->nraters, (int)$detail->nreal),
                'ratings' => $ratings, 'hasratings' => !empty($ratings), 'note' => $note,
                'apart' => $detail->apart, 'hascomments' => !empty($detail->comments), 'comments' => array_map(
                    fn($comment) => ['justification' => $comment->justification, 'answers' => $comment->answers],
                    $detail->comments
                ),
                'haslines' => !empty($detail->lines), 'lines' => array_map(fn($line) => ['text' => $line], $detail->lines),
                'oldercount' => $older ? get_string('strictercount_note', 'mod_contribution') : '',
                'strictercounturl' => $mayuse ? (new moodle_url('/mod/contribution/results.php', ['id' => $this->cm->id,
                    'roundid' => $roundid, 'do' => 'strictercount']))->out(false) : null,
                // Why there is no list, what a teacher can still do, and when what was written is shown.
                'onlyresult' => details::only_result($detail),
                'waits' => (string)$detail->waits];
        }
        $data['rounds'] = $rounds;
        $data['stillopen'] = itemised::notices(
            details::still_open($this->contribution, $this->userid),
            'review_waits',
            $this->context
        );
        $data['hasrounds'] = $rounds || $data['stillopen'];

        $inforce = [];
        $effective = overrides::effective($this->contribution, [$this->userid])[$this->userid] ?? null;
        foreach ([overrides::FACTOR, overrides::GRADE] as $target) {
            if ($effective && $effective->$target !== null) {
                $inforce[] = ['text' => get_string(
                    'review_inforce_' . $target,
                    'mod_contribution',
                    $target === overrides::GRADE ? $entity->grade($effective->$target) : result::number($effective->$target)
                ),
                    'url' => $canoverride ? (new moodle_url($base, ['do' => 'remove' . $target]))->out(false) : null,
                    'label' => get_string('review_action_remove', 'mod_contribution')];
            }
        }
        $data['inforce'] = $inforce;
        $data['hasinforce'] = !empty($inforce);

        $history = [];
        $names = [];
        $name = function (int $id) use (&$names): string {
            if (!array_key_exists($id, $names)) {
                $user = $id ? \core_user::get_user($id) : null;
                $names[$id] = $user ? fullname($user) : '-';
            }
            return $names[$id];
        };
        foreach (overrides::history($this->contribution, $this->userid) as $row) {
            $what = overrides::describe($row, $this->contribution, $this->context, true);
            // Proposals: who proposed and when, and what became of it.
            $proposer = (int)$row->proposedby;
            $a = (object)['proposer' => $name($proposer), 'note' => (string)($row->decisionnote ?? ''),
                'time' => userdate((int)$row->timecreated)];
            if (in_array($row->status, [overrides::PROPOSED, overrides::REJECTED, overrides::WITHDRAWN], true)) {
                $what .= ' ' . get_string('review_proposal_' . $row->status, 'mod_contribution', $a);
            } else if ($proposer && (int)$row->decidedby && $proposer !== (int)$row->decidedby) {
                $what .= ' ' . get_string('review_proposal_approved', 'mod_contribution', $a);
            }
            $history[] = ['time' => userdate(overrides::time_of($row)), 'who' => $name((int)$row->decidedby ?: $proposer),
                'what' => $what, 'reason' => (string)$row->reason];
        }
        $data['history'] = $history;
        $data['hashistory'] = !empty($history);

        // The proposals waiting: approve or reject them (not one's own under the four-eyes rule), or withdraw one's
        // own.
        $decide = $can('override_decide');
        $proposals = [];
        // The approver sees the result as it is now beside each proposal (the review's finding 6); a proposal made
        // against a result that has changed since is rejected or withdrawn, not approved.
        $now = get_string('review_proposal_now', 'mod_contribution', (object)['factor' => result::number($final->factor),
            'grade' => $entity->grade($final->grade)]);
        $open = $final->state !== result_store::ADJUDICATED;
        foreach (overrides::proposals($this->contribution, $this->userid) as $row) {
            $own = (int)$row->proposedby === $viewer;
            $url = fn(string $do) => (new moodle_url($base, ['do' => $do, 'overrideid' => $row->id]))->out(false);
            $stale = !overrides::proposal_current($this->contribution, $row);
            // Proposed before release 1.0.5 about one rater's ratings in a round hidden from the teachers too.
            $tells = overrides::tells_a_rating($this->contribution, (string)$row->target, (int)$row->roundid);
            $actions = [];
            if ($decide && $open && !$stale && !$tells && !($own && overrides::four_eyes())) {
                $actions[] = ['label' => get_string('review_action_approveproposal', 'mod_contribution'),
                    'url' => $url('approveproposal'), 'primary' => true];
            }
            if ($decide) {
                $actions[] = ['label' => get_string('review_action_rejectproposal', 'mod_contribution'),
                    'url' => $url('rejectproposal'), 'primary' => false];
            }
            if ($own && $canoverride) {
                $actions[] = ['label' => get_string('review_action_withdraw', 'mod_contribution'), 'url' => $url('withdraw'),
                    'primary' => false];
            }
            $proposals[] = ['what' => overrides::describe($row, $this->contribution, $this->context, true)
                . ($tells ? '. ' . get_string('review_proposal_onerater', 'mod_contribution') : ''),
                'reason' => (string)$row->reason, 'who' => $name((int)$row->proposedby), 'time' => userdate($row->timecreated),
                'now' => $now, 'stale' => $stale, 'actions' => $actions];
        }
        $data['proposals'] = $proposals;
        $data['hasproposals'] = !empty($proposals);

        $buttons = [];
        $button = fn(string $do, bool $primary = false) => ['label' => get_string('review_action_' . $do, 'mod_contribution'),
            'url' => (new moodle_url($base, ['do' => $do]))->out(false), 'primary' => $primary];
        if ($canoverride) {
            $buttons[] = $button('factor');
            $buttons[] = $button('grade');
        }
        if ($can('mark_reviewed')) {
            $buttons[] = $button('reviewed', true);
        }
        if ($can('adjudicate')) {
            $buttons[] = $button('adjudicate', true);
        }
        if ($can('reopen_adjudicated')) {
            $buttons[] = $button('reopen');
        }
        $data['buttons'] = $buttons;
        $data['hasbuttons'] = !empty($buttons);
        return $data;
    }
}
