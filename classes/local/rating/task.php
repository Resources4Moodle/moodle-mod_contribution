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

namespace mod_contribution\local\rating;

use context_module;
use mod_contribution\local\participation\policy;
use mod_contribution\local\round\round_manager;
use mod_contribution\local\round\round_settings;
use mod_contribution\local\round\salt;
use mod_contribution\local\round\snapshot;
use mod_contribution\rank\method_base;
use mod_contribution\rank\registry as methods;
use stdClass;

/**
 * What one rater rates in one round, worked out from the frozen allocation and snapshot.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class task {
    /** @var stdClass The activity. */
    public $contribution;
    /** @var stdClass The round. */
    public $round;
    /** @var context_module The activity's context. */
    public $context;
    /** @var int The rater. */
    public $raterid;
    /** @var method_base The round's ranking method. */
    public $method;
    /** @var array The method's configuration for the round. */
    public $config = [];
    /**
     * @var stdClass[] The criteria rated, by id: {id, name, description, weight}; one with id 0 for a method without
     *     criteria.
     */
    public $criteria = [];
    /** @var stdClass[] The cards, in order. */
    public $cards = [];
    /** @var int The rater's team in the round's snapshot (0 for a rater from outside the teams). */
    public $groupid = 0;
    /** @var bool Whether the rater led their team when the round opened. */
    public $islead = false;
    /** @var stdClass The rater's policy: justify, justifymin, prompts, allownotobserved, notobservedcap. */
    public $policy;
    /** @var stdClass The rater's own dates in the round (participation\dates): due, cutoff, extended, excused. */
    public $dates;
    /** @var stdClass[] The round's evidence questions, by id: asked about everyone rated but oneself. */
    public $questions = [];
    /** @var bool Whether the round asks for the two confidential nominations. */
    public $nominations = false;

    /**
     * The task of one rater in one round.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $round The round.
     * @param context_module $context The activity's context.
     * @param int $raterid The rater.
     * @return self
     */
    public static function for_rater(stdClass $contribution, stdClass $round, context_module $context, int $raterid): self {
        global $DB;
        $task = new self();
        $task->contribution = $contribution;
        $task->round = $round;
        $task->context = $context;
        $task->raterid = $raterid;
        $methodname = methods::exists((string)$round->rankmethod) ? (string)$round->rankmethod : methods::DEFAULT;
        $task->method = methods::get_method($methodname);
        $task->config = methods::config($methodname, $round->rankconfig);
        $task->criteria = self::load_criteria($round, $task->method, $context);
        $task->policy = self::base_policy($round);
        // The rater's own due date and cut-off: the round's, or an extension's.
        $task->dates = \mod_contribution\local\participation\dates::for_user($round, $raterid);
        // Evidence first: the round's questions and whether it asks for the nominations.
        $task->questions = evidence::questions((int)$round->id);
        $task->nominations = evidence::nominations_on($round);

        [$insql, $params] = $DB->get_in_or_equal([snapshot::ACTIVE, snapshot::LATEJOIN], SQL_PARAMS_NAMED);
        $params += ['roundid' => $round->id, 'userid' => $raterid];
        $mine = $DB->get_records_select(
            'contribution_snapshot',
            "roundid = :roundid AND userid = :userid AND state $insql",
            $params,
            'groupid DESC'
        );
        if (!$mine) {
            return $task;
        }
        $me = reset($mine);
        $task->groupid = (int)$me->groupid;
        $task->islead = !empty($me->islead);
        $task->policy = self::rater_policy($round, $task->islead);

        $pairs = $DB->get_records('contribution_allocation', ['roundid' => $round->id, 'raterid' => $raterid], 'displayorder, id');
        if (!$pairs) {
            return $task;
        }
        $type = round_manager::get_type((string)$round->roundtype);
        $byteam = [];
        foreach ($pairs as $pair) {
            $byteam[(int)$pair->rateegroupid][] = $pair;
        }

        // Self placement: the rater's only pair in their own team is themselves.
        $own = $byteam[$task->groupid] ?? [];
        $selfplacement = $type->allows_self() && $task->groupid && count($own) === 1
            && (int)reset($own)->rateeid === $raterid;
        $mates = [];
        if ($selfplacement) {
            $mates = $DB->get_fieldset_select(
                'contribution_snapshot',
                'userid',
                "roundid = :roundid AND groupid = :groupid AND userid <> :userid AND state $insql",
                ['groupid' => $task->groupid] + $params
            );
        }

        $ids = array_merge(array_map(fn($p) => (int)$p->rateeid, $pairs), array_map('intval', $mates));
        $names = self::names($ids, $context);
        $teamnames = $DB->get_records_menu('groups', ['id' => $task->groupid ?: -1], '', 'id, name');
        foreach ($byteam as $groupid => $teampairs) {
            $isown = $groupid && $groupid === $task->groupid;
            $card = (object)[
                'key' => self::card_key($round, $groupid, $isown),
                'groupid' => $groupid,
                'own' => $isown,
                'label' => $isown ? format_string($teamnames[$groupid] ?? '', true, ['context' => $context])
                    : (string)reset($teampairs)->teamalias,
                'selfplacement' => $isown && $selfplacement,
                'rows' => [],
            ];
            foreach ($teampairs as $pair) {
                $card->rows[] = (object)[
                    'key' => 'a' . $pair->id,
                    'allocationid' => (int)$pair->id,
                    'rateeid' => (int)$pair->rateeid,
                    // Names within one's own team, aliases across teams.
                    'label' => $isown ? $names[(int)$pair->rateeid] : (string)$pair->alias,
                    'alias' => (string)$pair->alias,
                    'isself' => (int)$pair->rateeid === $raterid,
                    'displayorder' => (int)$pair->displayorder,
                    'optional' => !empty($pair->optional),
                    'statement' => null,
                ];
            }
            if ($card->selfplacement) {
                foreach ($mates as $userid) {
                    $card->rows[] = (object)['key' => 'u' . $userid, 'allocationid' => 0, 'rateeid' => (int)$userid,
                        'label' => $names[(int)$userid], 'alias' => '', 'isself' => false, 'displayorder' => 0,
                        'optional' => false, 'statement' => null];
                }
                // The rater is shown at a place of their own, the same at every visit.
                $random = salt::random($round, 'place:' . $raterid, (int)$round->id * 31 + $raterid);
                $card->rows = $random->shuffle($card->rows);
                foreach ($card->rows as $position => $row) {
                    $row->displayorder = $position;
                }
            }
            $task->cards[] = $card;
        }
        usort($task->cards, fn($a, $b) => ($b->own <=> $a->own) ?: strnatcasecmp($a->label, $b->label));
        if ($type->shows_statements()) {
            $task->add_statements();
        }
        return $task;
    }

    /**
     * The key of a card, which the page, the web services and the command line send back: "g" and the team's id for the
     * rater's own team; for another team, whose alias hides which it is, "c" and a handle only the round's salt gives.
     *
     * @param stdClass $round The round.
     * @param int $groupid The team rated.
     * @param bool $own Whether it is the rater's own team.
     * @return string
     */
    public static function card_key(stdClass $round, int $groupid, bool $own): string {
        $salt = salt::of($round);
        return $own || $salt === '' ? 'g' . $groupid : 'c' . salt::handle($salt, 'card:' . $groupid);
    }

    /**
     * The criteria a round's method rates: the round's criteria in order, or one entry with id 0.
     *
     * @param stdClass $round The round.
     * @param method_base $method Its method.
     * @param context_module $context The activity's context.
     * @return stdClass[] id => {id, name, description, weight}
     */
    protected static function load_criteria(stdClass $round, method_base $method, context_module $context): array {
        global $DB;
        if (!$method->uses_criteria()) {
            return [0 => (object)['id' => 0, 'name' => '', 'description' => '', 'weight' => 1.0]];
        }
        $out = [];
        foreach ($DB->get_records('contribution_criteria', ['roundid' => $round->id], 'sortorder, id') as $criterion) {
            $out[(int)$criterion->id] = (object)[
                'id' => (int)$criterion->id,
                'name' => format_string($criterion->name, true, ['context' => $context]),
                'description' => format_text((string)$criterion->description, FORMAT_PLAIN, ['context' => $context]),
                'weight' => (float)$criterion->weight,
            ];
        }
        return $out;
    }

    /**
     * The round's own rules for justification, prompts and "couldn't observe".
     *
     * @param stdClass $round The round.
     * @return stdClass {justify, justifymin, prompts, allownotobserved, notobservedcap}
     */
    protected static function base_policy(stdClass $round): stdClass {
        $prompts = array_values(array_intersect(round_settings::PROMPTS, explode(',', (string)$round->prompts)));
        // The second prompt, what each person did well: a second text per person, kept as the prompt "welldone" of the
        // rating's feedback and required on submission.
        $welldone = !empty($round->askwelldone);
        if ($welldone) {
            $prompts[] = self::WELLDONE;
        }
        return (object)[
            'justify' => in_array($round->justify, round_settings::JUSTIFY, true) ? (string)$round->justify : 'none',
            'justifymin' => max(0, (int)$round->justifymin),
            'prompts' => $prompts,
            'welldone' => $welldone,
            'welldonemin' => $welldone ? max(1, (int)($round->welldonemin ?? 1)) : 0,
            'allownotobserved' => !empty($round->allownotobserved),
            'notobservedcap' => !empty($round->allownotobserved) ? max(0, (int)$round->notobservedcap) : 0,
        ];
    }

    /** @var string The prompt key of the text on what a person did well. */
    const WELLDONE = 'welldone';

    /**
     * A rater's rules: the round's, made stricter for a lead by the round's lead policy: every position justified, a
     * longer minimum, and no "couldn't observe" in rounds rated within the team.
     *
     * @param stdClass $round The round.
     * @param bool $islead Whether the rater led their team when the round opened.
     * @return stdClass
     */
    public static function rater_policy(stdClass $round, bool $islead): stdClass {
        $policy = self::base_policy($round);
        if (!$islead) {
            return $policy;
        }
        $lead = policy::lead_policy($round->leadpolicy ?? null);
        if (!empty($lead['justifyall'])) {
            $policy->justify = 'all';
        }
        // Never longer than a text may be, so a lead can always submit.
        $policy->justifymin = min(
            ranking_validator::MAXTEXT,
            (int)ceil($policy->justifymin * max(1, (float)$lead['justifyminmultiplier']))
        );
        if (empty($lead['allownotobserved']) && round_manager::get_type((string)$round->roundtype)->rates_own_team()) {
            $policy->allownotobserved = false;
            $policy->notobservedcap = 0;
        }
        return $policy;
    }

    /**
     * Full names of some users, as this activity shows them.
     *
     * @param int[] $userids The users.
     * @param context_module $context The activity's context.
     * @return string[] userid => name
     */
    protected static function names(array $userids, context_module $context): array {
        global $DB;
        $out = [];
        if (!$userids) {
            return $out;
        }
        $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
        $viewfull = has_capability('moodle/site:viewfullnames', $context);
        foreach ($DB->get_records_list('user', 'id', array_unique($userids), '', $fields) as $user) {
            $out[(int)$user->id] = fullname($user, $viewfull);
        }
        foreach ($userids as $userid) {
            $out[(int)$userid] = $out[(int)$userid] ?? get_string('unknownuser', 'mod_contribution', (int)$userid);
        }
        return $out;
    }

    /**
     * Adds the contribution statements of the people rated to their rows (cross-team rounds).
     *
     * @return void
     */
    protected function add_statements(): void {
        $rows = [];
        foreach ($this->cards as $card) {
            foreach ($card->rows as $row) {
                $rows[$row->rateeid][] = $row;
            }
        }
        foreach (statement::for_rating($this->contribution, $this->context, array_keys($rows)) as $userid => $html) {
            foreach ($rows[$userid] as $row) {
                $row->statement = $html;
            }
        }
    }

    /**
     * Whether the rater has anybody to rate.
     *
     * @return bool
     */
    public function is_empty(): bool {
        return !$this->cards;
    }

    /**
     * The ids of the criteria rated ([0] for a method without criteria).
     *
     * @return int[]
     */
    public function criterion_ids(): array {
        return array_map('intval', array_keys($this->criteria));
    }

    /**
     * The rows that are stored, by allocation id, each with its card.
     *
     * @return stdClass[] allocationid => {row, card}
     */
    public function stored_rows(): array {
        $out = [];
        foreach ($this->cards as $card) {
            foreach (method_base::stored_keys($card) as $row) {
                $out[$row->allocationid] = (object)['row' => $row, 'card' => $card];
            }
        }
        return $out;
    }

    /**
     * The gap that applies to a card's list for each number of people the rater may have observed, from everyone on it
     * down to two, with what the rater reads about it (method_base:least_gap()): for the page, its script, the web
     * service and the command line.
     *
     * @param stdClass $card The card.
     * @return array[] {people, gap, text}
     */
    public function gaps(stdClass $card): array {
        $out = [];
        for ($people = $card->selfplacement ? 0 : count($card->rows); $people > 1; $people--) {
            $gap = $this->method->least_gap($this->config, $people);
            if ($gap === null) {
                return [];
            }
            $out[] = ['people' => $people, 'gap' => $gap, 'text' => $this->method->gap_text($this->config, $people)];
        }
        return $out;
    }

    /**
     * The task as plain values, for the web service and the command line: the round, the rater's policy, the criteria,
     * the cards and their rows, the submission and what is stored.
     *
     * @param stdClass|null $submission The rater's submission.
     * @param int|null $now The time.
     * @return array
     */
    public function export(?stdClass $submission, ?int $now = null): array {
        $now = $now ?? time();
        [$values, $notobserved, $texts] = submission::load($this, $submission);
        $settings = [];
        foreach ($this->method->export_for_page($this->config) as $name => $value) {
            $settings[] = ['name' => (string)$name, 'value' => (string)$value];
        }
        $cards = [];
        foreach ($this->cards as $card) {
            $rows = [];
            foreach ($card->rows as $row) {
                $rows[] = ['key' => $row->key, 'allocationid' => $row->allocationid, 'label' => $row->label,
                    'isself' => $row->isself, 'statement' => (string)$row->statement];
            }
            // How far apart the highest and the lowest of the list must be, when everyone on it is rated.
            $cards[] = ['key' => $card->key, 'label' => $card->label, 'own' => $card->own,
                'selfplacement' => $card->selfplacement, 'rows' => $rows,
                'leastapart' => $card->selfplacement ? 0 : $this->method->least_apart($this->config, count($rows)),
                'gaps' => $this->gaps($card)];
        }
        $stored = $this->stored_rows();
        $ratings = [];
        foreach ($values as $criterionid => $list) {
            foreach ($list as $key => $value) {
                foreach ($stored as $allocationid => $item) {
                    if ($item->row->key === $key) {
                        $ratings[] = ['allocationid' => $allocationid, 'criterionid' => (int)$criterionid,
                            'value' => (float)$value, 'notobserved' => false];
                    }
                }
            }
        }
        foreach ($notobserved as $allocationid) {
            $ratings[] = ['allocationid' => (int)$allocationid, 'criterionid' => 0, 'value' => null, 'notobserved' => true];
        }
        $comments = [];
        foreach ($texts as $allocationid => $text) {
            $feedback = [];
            foreach ((array)$text->feedback as $prompt => $answer) {
                $feedback[] = ['prompt' => (string)$prompt, 'text' => (string)$answer];
            }
            $comments[] = ['allocationid' => (int)$allocationid, 'justification' => (string)$text->justification,
                'feedback' => $feedback];
        }
        $refusal = submission::refusal($this, $submission, $now);
        // Evidence first and the moment of rating, as the rating page has them.
        $extras = submission::load_extras($this, $submission);
        $questions = [];
        foreach ($this->questions as $question) {
            $levels = [];
            foreach (evidence::LEVELS as $level) {
                $levels[] = ['level' => $level, 'label' => evidence::level_name($level),
                    'anchor' => format_string($question->anchors[$level], true, ['context' => $this->context])];
            }
            $questions[] = ['id' => $question->id, 'text' => format_string($question->text, true, ['context' => $this->context]),
                'weight' => $question->weight, 'levels' => $levels];
        }
        $answers = [];
        foreach ($extras->answers as $allocationid => $levels) {
            foreach ($levels as $questionid => $level) {
                $answers[] = ['allocationid' => $allocationid, 'questionid' => $questionid, 'level' => $level];
            }
        }
        $skip = array_flip(array_map('intval', $notobserved));
        $proposal = [];
        foreach ($this->cards as $card) {
            foreach (split::proposal($this, $card, $extras->answers, $skip) as $allocationid => $points) {
                $proposal[] = ['allocationid' => $allocationid, 'points' => $points];
            }
        }
        $nominees = [];
        foreach (($this->nominations ? evidence::nominees($this) : []) as $userid => $label) {
            $nominees[] = ['userid' => $userid, 'label' => $label];
        }
        $nominated = [];
        foreach ($extras->nominations as $kind => $userid) {
            $nominated[] = ['kind' => $kind, 'userid' => $userid];
        }
        $reasons = [];
        foreach ($extras->reasons as $allocationid => $text) {
            $reasons[] = ['allocationid' => $allocationid, 'text' => $text];
        }
        $flat = [];
        foreach ($extras->flatreasons as $card => $text) {
            $flat[] = ['card' => (string)$card, 'text' => $text];
        }
        return [
            'whoseeswhat' => visibility_text::for_task($this),
            'questions' => $questions,
            'answers' => $answers,
            'proposal' => $proposal,
            'tolerance' => $this->method->proposes() ? evidence::tolerance((int)($this->config['total'] ?? 100)) : 0.0,
            'reasons' => $reasons,
            'flatreasons' => $flat,
            'nominations' => $this->nominations,
            'nominees' => $nominees,
            'nominated' => $nominated,
            'roundid' => (int)$this->round->id,
            'name' => format_string($this->round->name, true, ['context' => $this->context]),
            'roundstatus' => (string)$this->round->status,
            'timedue' => (int)$this->dates->due,
            'timecutoff' => (int)$this->dates->cutoff,
            'method' => $this->method->get_type(),
            'widget' => $this->method->get_widget(),
            'settings' => $settings,
            'nearequal' => split::near_equal($this),
            'anonymity' => anonymity::sentence_for_task($this),
            'justify' => $this->policy->justify,
            'justifymin' => $this->policy->justifymin,
            'prompts' => $this->policy->prompts,
            'welldonemin' => (int)$this->policy->welldonemin,
            'allownotobserved' => $this->policy->allownotobserved,
            'notobservedcap' => $this->policy->notobservedcap,
            'criteria' => array_values(array_map(fn($c) => ['id' => $c->id, 'name' => $c->name], $this->criteria)),
            'cards' => $cards,
            'status' => (string)($submission->status ?? submission::NOTSTARTED),
            'timesubmitted' => (int)($submission->timesubmitted ?? 0),
            'canedit' => $refusal === null,
            'reason' => $refusal === null ? '' : get_string($refusal, 'mod_contribution'),
            'ratings' => $ratings,
            'comments' => $comments,
        ];
    }

    /**
     * A card by its key.
     *
     * @param string $key The key (card_key()).
     * @return stdClass|null
     */
    public function get_card(string $key): ?stdClass {
        foreach ($this->cards as $card) {
            if ($card->key === $key) {
                return $card;
            }
        }
        return null;
    }
}
