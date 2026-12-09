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
use mod_contribution\local\moderation\comments;
use mod_contribution\local\moderation\moderator;
use mod_contribution\local\moderation\queue;
use mod_contribution\local\moderation\word_filter;
use mod_contribution\local\rating\anonymity;
use mod_contribution\local\review\details;
use moodle_url;
use stdClass;

/**
 * The moderation queue (moderation.php, Section 12.2), rendered with the mod_contribution/moderation_page template.
 *
 * The filters (round, team, marked words, state), the counts, and one page of the comments: each with its round, team,
 * the person rated and the rater, its state in words, the marked words named and highlighted, the history (who, when,
 * the note), a line when the rater submitted again after the latest step, and the actions the viewer may take: Approve
 * (a form sent by POST with the session key), Withhold, or for a withheld comment Show it again and Change the note
 * (both need a note). There is no action that edits a comment. "Approve the comments not looked at yet" acts on the
 * list as filtered. Each action shows exactly when local\features allows it for the viewer (D29).
 *
 * The page names a comment by its key (local\moderation\comments::key()) in its element ids, links and forms, never by
 * its rating id. In a round anonymous to everyone the rater is "Rater n", numbered as on the review page (M4.1-07,
 * DECISIONS M5.1-05), and each person's comments come in that order, never in the order they were submitted.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class moderation_page implements renderable, templatable {
    /** @var string[] The badge of each state; its words say the state, so colour is never the only sign. */
    const BADGES = [
        queue::WAITING => 'badge bg-secondary text-dark',
        queue::APPROVED => 'badge bg-success text-white',
        queue::WITHHELD => 'badge bg-warning text-dark',
    ];

    /** @var stdClass The activity. */
    protected $contribution;
    /** @var \cm_info|stdClass The course module. */
    protected $cm;
    /** @var context_module The activity's context. */
    protected $context;
    /** @var queue The list. */
    protected $queue;
    /** @var int The page of the list, from 0. */
    protected $page;

    /**
     * Sets the page up.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param queue $queue The list, with the viewer's groups and the filters.
     * @param int $page The page of the list, from 0.
     */
    public function __construct(stdClass $contribution, $cm, context_module $context, queue $queue, int $page = 0) {
        $this->contribution = $contribution;
        $this->cm = $cm;
        $this->context = $context;
        $this->queue = $queue;
        $this->page = max(0, $page);
    }

    /**
     * The page's address with a list's filters (the ones set) and page.
     *
     * @param \cm_info|stdClass $cm The course module.
     * @param array $filters {roundid, groupid, marked, state} (queue::filters()).
     * @param int $page The page, from 0.
     * @param array $more Further parameters.
     * @return moodle_url
     */
    public static function url($cm, array $filters, int $page = 0, array $more = []): moodle_url {
        $params = ['id' => (int)$cm->id];
        foreach (['roundid', 'groupid', 'marked', 'state'] as $name) {
            if (!empty($filters[$name])) {
                $params[$name] = $filters[$name];
            }
        }
        if ($page > 0) {
            $params['page'] = $page;
        }
        return new moodle_url('/mod/contribution/moderation.php', $params + $more);
    }

    /**
     * The review list's button to the moderation and its notice of the comments to look at, for output\review_list
     * (Section 13.5: the review queue holds everything that asks for a teacher's look); null when the viewer does not
     * reach the moderation. The button opens the list of exactly the comments it counts.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $userid The viewer.
     * @return array|null {button: {label, primary, url}, notice: {text} or null}
     */
    public static function review_list_entry(stdClass $contribution, $cm, context_module $context, int $userid): ?array {
        if (!features::can('moderation', $contribution, $cm, $context, $userid)) {
            return null;
        }
        $waiting = count(queue::marked_waiting($contribution, group_access::allowed_groups($cm, $userid)));
        // With comments to look at, the button opens the list of those comments (the same filter, the same count).
        $url = self::url($cm, $waiting ? ['state' => queue::TOLOOK] : []);
        $label = $waiting ? get_string('moderation_button_waiting', 'mod_contribution', $waiting)
            : get_string('moderation_button', 'mod_contribution');
        $notice = 'moderation_notice_waiting' . ($waiting === 1 ? '_one' : '');
        return [
            'button' => ['label' => $label, 'primary' => $waiting > 0, 'url' => $url->out(false)],
            'notice' => $waiting ? ['text' => get_string($notice, 'mod_contribution', $waiting)] : null,
        ];
    }

    /**
     * Exports the data the template needs.
     *
     * @param renderer_base $output The renderer.
     * @return array Context for mod_contribution/moderation_page.
     */
    public function export_for_template(renderer_base $output): array {
        global $USER;
        $viewer = (int)$USER->id;
        $filters = $this->queue->filters();
        $comments = $this->queue->comments();
        $total = count($comments);
        $perpage = queue::PERPAGE;
        $page = min($this->page, max(0, (int)ceil($total / $perpage) - 1));
        $shown = array_slice($comments, $page * $perpage, $perpage, true);
        $canact = features::can('moderate', $this->contribution, $this->cm, $this->context, $viewer);
        $rounds = $this->queue->rounds();
        $teams = $this->queue->teams();
        $names = $this->names($shown);
        $words = new word_filter();
        $base = self::url($this->cm, $filters, $page);

        $items = [];
        $numbers = [];
        foreach ($shown as $comment) {
            $round = $rounds[(int)$comment->roundid];
            $person = (int)$comment->roundid . ':' . (int)$comment->rateeid;
            if ($round->anonymity === anonymity::ANON_ALL && !isset($numbers[$person])) {
                // Numbered once for each person, as the review page numbers them.
                $numbers[$person] = self::rater_numbers($round, (int)$comment->rateeid);
            }
            $items[] = $this->item($comment, $round, $teams, $names, $numbers[$person] ?? [], $words, $canact, $filters, $page);
        }
        $waiting = $this->queue->waiting();
        $approveall = null;
        if ($canact && $waiting) {
            $count = count($waiting);
            $key = 'moderation_do_approveall' . ($count === 1 ? '_one' : '');
            $approveall = ['label' => get_string($key, 'mod_contribution', $count),
                'url' => self::url($this->cm, $filters, 0, ['do' => 'approveall'])->out(false)];
        }
        $summary = $this->queue->summary();
        $params = [];
        foreach (['roundid', 'groupid', 'marked', 'state'] as $name) {
            if (!empty($filters[$name])) {
                $params[] = ['name' => $name, 'value' => $filters[$name]];
            }
        }
        if ($page > 0) {
            $params[] = ['name' => 'page', 'value' => $page];
        }
        return [
            'actionurl' => (new moodle_url('/mod/contribution/moderation.php'))->out(false),
            'cmid' => (int)$this->cm->id,
            'selectclass' => theme_classes::select(),
            'sesskey' => sesskey(),
            'params' => $params,
            'filters' => $this->filter_options($filters, $rounds, $teams),
            'help' => [
                'round' => $output->help_icon('moderation_filter_round', 'mod_contribution'),
                'team' => $output->help_icon('moderation_filter_team', 'mod_contribution'),
                'words' => $output->help_icon('moderation_filter_words', 'mod_contribution'),
                'state' => $output->help_icon('moderation_filter_state', 'mod_contribution'),
            ],
            'summary' => get_string('moderation_summary' . ($summary->total === 1 ? '_one' : ''), 'mod_contribution', $summary),
            'nowords' => $words->is_empty(),
            'comments' => $items,
            'hascomments' => !empty($items),
            'approveall' => $approveall,
            'pagingbar' => $total > $perpage ? $output->render(new \paging_bar($total, $page, $perpage, $base)) : '',
        ];
    }

    /**
     * The choices of the filters, the list's own selected.
     *
     * @param array $filters The list's filters.
     * @param stdClass[] $rounds The finished rounds.
     * @param string[] $teams groupid => name.
     * @return array {rounds, teams, words, states}: each [{value, label, selected}]
     */
    protected function filter_options(array $filters, array $rounds, array $teams): array {
        $options = fn(array $choices, $current) => array_map(
            fn($value, $label) => ['value' => $value, 'label' => $label, 'selected' => (string)$value === (string)$current],
            array_keys($choices),
            array_values($choices)
        );
        $roundchoices = [0 => get_string('moderation_filter_round_all', 'mod_contribution')];
        foreach ($rounds as $round) {
            $roundchoices[(int)$round->id] = format_string($round->name, true, ['context' => $this->context, 'escape' => false]);
        }
        $teamchoices = [0 => get_string('moderation_filter_team_all', 'mod_contribution')];
        foreach ($teams as $groupid => $name) {
            $teamchoices[$groupid] = format_string($name, true, ['context' => $this->context, 'escape' => false]);
        }
        $states = ['' => get_string('moderation_filter_state_any', 'mod_contribution')];
        foreach (queue::STATES as $state) {
            $states[$state] = get_string('moderation_state_' . $state, 'mod_contribution');
        }
        $states[queue::TOLOOK] = get_string('moderation_filter_state_tolook', 'mod_contribution');
        return [
            'rounds' => $options($roundchoices, $filters['roundid']),
            'teams' => $options($teamchoices, $filters['groupid']),
            'words' => $options([0 => get_string('moderation_filter_words_all', 'mod_contribution'),
                1 => get_string('moderation_filter_words_marked', 'mod_contribution')], $filters['marked']),
            'states' => $options($states, $filters['state']),
        ];
    }

    /**
     * One comment as the template shows it.
     *
     * @param stdClass $comment The comment (local\moderation\comments::read()).
     * @param stdClass $round Its round.
     * @param string[] $teams groupid => name.
     * @param string[] $names userid => full name, of the people of the page.
     * @param int[] $numbers raterid => number, of the person's raters in a round anonymous to everyone (rater_numbers()).
     * @param word_filter $words The word filter.
     * @param bool $canact Whether the viewer may act on comments.
     * @param array $filters The list's filters.
     * @param int $page The page.
     * @return array
     */
    protected function item(
        stdClass $comment,
        stdClass $round,
        array $teams,
        array $names,
        array $numbers,
        word_filter $words,
        bool $canact,
        array $filters,
        int $page
    ): array {
        $state = queue::state_of($comment);
        $key = comments::key($comment);
        $format = get_string('strftimedatetimeshort', 'langconfig');
        $team = $teams[(int)$comment->groupid] ?? '-';
        $described = self::describe($comment, $round, $team, $names, $this->context, $numbers);
        $history = [];
        foreach (moderator::steps($comment->history, $names) as $step) {
            $history[] = ['text' => get_string('moderation_history_' . $step->action, 'mod_contribution', (object)[
                'who' => $step->who, 'when' => userdate($step->timecreated, $format)]), 'note' => $step->note];
        }
        $act = fn(string $do) => $canact ? self::url($this->cm, $filters, $page, ['do' => $do, 'comment' => $key])->out(false)
            : null;
        return [
            'id' => 'mod_contribution-comment-' . $key,
            'key' => $key,
            'title' => $described['title'],
            'byline' => $described['byline'],
            'statekey' => $state,
            'state' => get_string('moderation_state_' . $state, 'mod_contribution'),
            'badgeclass' => self::BADGES[$state],
            'withheld' => $state === queue::WITHHELD,
            'changed' => !empty($comment->changed),
            'text' => self::text($comment, $words),
            'note' => $state === queue::WITHHELD ? (string)$comment->note : '',
            'history' => $history,
            'hashistory' => !empty($history),
            'approve' => $canact && $state === queue::WAITING,
            'withholdurl' => $state === queue::WITHHELD ? null : $act('withhold'),
            'showurl' => $state === queue::WITHHELD ? $act('approve') : null,
            'changenoteurl' => $state === queue::WITHHELD ? $act('withhold') : null,
        ];
    }

    /**
     * The numbers of a person's raters in a round anonymous to everyone, as the review page gives them
     * (local\review\details::numbering() over everyone who rates the person).
     *
     * @param stdClass $round The round.
     * @param int $rateeid The person rated.
     * @return int[] raterid => number (1 to n).
     */
    public static function rater_numbers(stdClass $round, int $rateeid): array {
        global $DB;
        $raterids = $DB->get_fieldset_select(
            'contribution_allocation',
            'DISTINCT raterid',
            'roundid = ? AND rateeid = ?',
            [$round->id, $rateeid]
        );
        return array_flip(details::numbering($round, $rateeid, $raterids));
    }

    /**
     * Whom a comment is about and who wrote it, where, as staff see it (plain text): the rater by name, or by number
     * in a round anonymous to everyone (M4.1-07).
     *
     * @param stdClass $comment The comment (local\moderation\comments::read()).
     * @param stdClass $round Its round.
     * @param string $team Its team's name (not formatted).
     * @param string[] $names userid => full name, holding the person rated and the rater.
     * @param context_module $context The activity's context.
     * @param int[]|null $numbers raterid => number of the person's raters (rater_numbers()), or null to read them here.
     * @return array {title, byline}
     */
    public static function describe(
        stdClass $comment,
        stdClass $round,
        string $team,
        array $names,
        context_module $context,
        ?array $numbers = null
    ): array {
        if ($round->anonymity === anonymity::ANON_ALL) {
            $numbers = $numbers ?? self::rater_numbers($round, (int)$comment->rateeid);
            $number = $numbers[(int)$comment->raterid] ?? 0;
            $by = $number ? get_string('review_rater_number', 'mod_contribution', $number)
                : get_string('review_rater_hidden', 'mod_contribution');
        } else {
            $by = $names[(int)$comment->raterid] ?? '-';
        }
        $where = (object)['by' => $by, 'round' => format_string($round->name, true, ['context' => $context, 'escape' => false]),
            'team' => format_string($team, true, ['context' => $context, 'escape' => false])];
        return ['title' => get_string('moderation_about', 'mod_contribution', $names[(int)$comment->rateeid] ?? '-'),
            'byline' => get_string('moderation_byline', 'mod_contribution', $where)];
    }

    /**
     * One comment as the note form and the confirmation show it, read-only (HTML): whom it is about, who wrote it, its
     * text with the marked words, the note in force when it is withheld, and whether the rater submitted again since.
     *
     * @param renderer_base $output The renderer.
     * @param stdClass $contribution The activity.
     * @param stdClass $comment The comment (local\moderation\comments::read()).
     * @param context_module $context The activity's context.
     * @return string HTML.
     */
    public static function comment_html(
        renderer_base $output,
        stdClass $contribution,
        stdClass $comment,
        context_module $context
    ): string {
        global $DB;
        $round = \mod_contribution\local\round\round_manager::get_round((int)$contribution->id, (int)$comment->roundid);
        $team = (string)$DB->get_field('groups', 'name', ['id' => (int)$comment->groupid]);
        $names = [];
        $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
        foreach ($DB->get_records_list('user', 'id', [(int)$comment->rateeid, (int)$comment->raterid], '', $fields) as $user) {
            $names[(int)$user->id] = fullname($user);
        }
        $described = self::describe($comment, $round, $team === '' ? '-' : $team, $names, $context);
        $html = \html_writer::tag('p', s($described['title']), ['class' => 'mb-0 mod_contribution-bold'])
            . \html_writer::tag('p', s($described['byline']), ['class' => 'small text-muted mb-1'])
            . $output->render_from_template('mod_contribution/moderation_comment', self::text($comment, new word_filter()));
        if (!empty($comment->changed)) {
            $html .= \html_writer::tag('p', s(get_string('moderation_changed', 'mod_contribution')), ['class' => 'small mb-0']);
        }
        return $html;
    }

    /**
     * A comment's text for teachers, for the mod_contribution/moderation_comment template: the justification and the
     * prompt answers with the marked words highlighted, and the marked words named in text.
     *
     * @param stdClass $comment The comment (local\moderation\comments::read()).
     * @param word_filter $words The word filter.
     * @return array {justification (HTML or ''), answers: [{label, html}], wordsline (text or '')}
     */
    public static function text(stdClass $comment, word_filter $words): array {
        $justification = trim((string)$comment->justification);
        $answers = [];
        foreach ($comment->answers as $answer) {
            $answers[] = ['label' => (string)$answer['label'], 'html' => $words->highlight((string)$answer['text'])];
        }
        return [
            'justification' => $justification === '' ? '' : $words->highlight($justification),
            'answers' => $answers,
            'wordsline' => $comment->words
                ? get_string('moderation_markedwords', 'mod_contribution', implode(', ', $comment->words)) : '',
        ];
    }

    /**
     * The full names of the people of some comments: the people rated, the raters and who acted on them.
     *
     * @param stdClass[] $comments The comments.
     * @return string[] userid => full name.
     */
    protected function names(array $comments): array {
        global $DB;
        $ids = [];
        foreach ($comments as $comment) {
            $ids[] = (int)$comment->rateeid;
            $ids[] = (int)$comment->raterid;
            foreach ($comment->history as $step) {
                $ids[] = (int)$step->usermodified;
            }
        }
        $ids = array_values(array_unique(array_filter($ids)));
        $out = [];
        if ($ids) {
            $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
            foreach ($DB->get_records_list('user', 'id', $ids, '', $fields) as $user) {
                $out[(int)$user->id] = fullname($user);
            }
        }
        return $out;
    }
}
