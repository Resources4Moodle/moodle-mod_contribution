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

namespace mod_contribution\local\integrity;

use context_module;
use mod_contribution\local\calculation\engine;
use mod_contribution\local\features;
use mod_contribution\local\refused;
use mod_contribution\local\review\details;
use mod_contribution\local\review\itemised;
use mod_contribution\local\review\overrides;
use mod_contribution\local\round\activity_lock;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * One decision for a cluster or a selection of flags, and for a team (23.9): applied in one step under the activity's
 * lock, every item checked on its own (the teacher's groups, the flag's state, the person's result not adjudicated),
 * recorded as one row of contribution_decision, on every flag it decided (with the note and the decider) and on every
 * override it wrote (decisionid), and undone as one step.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class decisions {
    /** @var string Dismiss the flags. */
    const DISMISS = 'dismiss';
    /** @var string Leave out the members' ratings of each other. */
    const EXCLUDEMUTUAL = 'excludemutual';
    /** @var string Leave out every rating the members gave. */
    const EXCLUDEALL = 'excludeall';
    /** @var string Give the members' ratings less weight. */
    const LESSWEIGHT = 'lessweight';
    /** @var string The members' factors from the other teams' reviews. */
    const REVIEWFACTOR = 'reviewfactor';
    /** @var string Write to the members. */
    const MESSAGE = 'message';
    /** @var string[] Every kind, in the order the page offers them. */
    const KINDS = [self::DISMISS, self::EXCLUDEMUTUAL, self::EXCLUDEALL, self::LESSWEIGHT, self::REVIEWFACTOR,
        self::MESSAGE];
    /** @var string[] The kinds that change results. */
    const CHANGES = [self::EXCLUDEMUTUAL, self::EXCLUDEALL, self::LESSWEIGHT, self::REVIEWFACTOR];

    /** @var string A decision in effect. */
    const APPLIED = 'applied';
    /** @var string A decision undone. */
    const UNDONE = 'undone';

    /** @var string The flag history's action for a decision. */
    const ACTION = 'decision';

    /**
     * The flags of a selection the teacher may decide, read inside the lock: those of the activity's finished rounds in
     * the teacher's groups, each with why another is refused.
     *
     * @param stdClass $contribution The activity.
     * @param int[] $flagids The flags chosen.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param string $kind The decision.
     * @return array [flags (id => flag), refused (id => reason string identifier)]
     */
    protected static function select(stdClass $contribution, array $flagids, ?array $allowed, string $kind): array {
        $flags = [];
        $refused = [];
        foreach (array_unique(array_map('intval', $flagids)) as $flagid) {
            $flag = flag_store::get($contribution, $allowed, $flagid);
            if (!$flag) {
                $refused[$flagid] = 'err_decision_notyours';
            } else if (
                $kind === self::MESSAGE ? !in_array($flag->status, flag_store::MESSAGEABLE, true)
                : $flag->status !== runner::OPEN
            ) {
                $refused[$flagid] = 'err_flag_notopen';
            } else if (
                in_array($kind, self::CHANGES, true)
                    && itemised::guards(round_manager::get_round((int)$contribution->id, (int)$flag->roundid))
            ) {
                // What it changes, and for whom, would tell whom the flag is about and what they gave.
                $refused[$flagid] = 'err_decision_hidden';
            } else {
                $flags[$flagid] = $flag;
            }
        }
        return [$flags, $refused];
    }

    /**
     * Whom a decision on some flags is for, as the teacher may know it: the students the flags link; of a round that
     * hides its raters from the teachers too only the people a flag names, never how many raters it is about, and for a
     * message every rater of the team it is filed under.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param array $flags The flags.
     * @param string $kind The decision.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @return int[]
     */
    public static function members(stdClass $contribution, $cm, array $flags, string $kind, ?array $allowed): array {
        $rounds = round_manager::get_rounds((int)$contribution->id);
        $out = [];
        foreach ($flags as $flag) {
            $round = $rounds[(int)$flag->roundid];
            $people = clusters::members([$flag]);
            if (itemised::guards($round)) {
                $people = $kind === self::MESSAGE ? flag_store::recipients($cm, $flag, $round, $allowed)
                    : card_findings::people(json_decode((string)$flag->details, true) ?: []);
            }
            $out += array_combine($people, $people);
        }
        sort($out);
        return array_values($out);
    }

    /**
     * The ratings a decision acts on: for each round of the flags, the members' ratings (of each other only, or all of
     * them), submitted.
     *
     * @param array $flags The flags (records).
     * @param int[] $members The members.
     * @param bool $mutual Only the members' ratings of each other.
     * @return stdClass[] Items {roundid, raterid, rateeid}.
     */
    public static function ratings(array $flags, array $members, bool $mutual): array {
        global $DB;
        $rounds = array_values(array_unique(array_map(fn($f) => (int)$f->roundid, $flags)));
        if (!$rounds || !$members) {
            return [];
        }
        [$rin, $params] = $DB->get_in_or_equal($rounds, SQL_PARAMS_NAMED, 'r');
        [$min, $mparams] = $DB->get_in_or_equal($members, SQL_PARAMS_NAMED, 'm');
        $where = "a.roundid $rin AND a.raterid $min AND a.raterid <> a.rateeid AND s.status IN ('submitted', 'late')";
        if ($mutual) {
            [$min2, $mparams2] = $DB->get_in_or_equal($members, SQL_PARAMS_NAMED, 'n');
            $where .= " AND a.rateeid $min2";
            $mparams += $mparams2;
        }
        $rows = $DB->get_recordset_sql(
            "SELECT a.id, a.roundid, a.raterid, a.rateeid
               FROM {contribution_allocation} a
               JOIN {contribution_submission} s ON s.roundid = a.roundid AND s.raterid = a.raterid
              WHERE $where
           ORDER BY a.roundid, a.raterid, a.rateeid",
            $params + $mparams
        );
        $out = [];
        foreach ($rows as $row) {
            $out[] = (object)['roundid' => (int)$row->roundid, 'raterid' => (int)$row->raterid, 'rateeid' => (int)$row->rateeid];
        }
        $rows->close();
        return $out;
    }

    /**
     * Applies one decision to a cluster or a selection of flags.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int[] $flagids The flags.
     * @param string $kind One of KINDS.
     * @param string $note The note: the reason of every change, the words of a message.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups when limited to them, or null.
     * @param array $params weight (LESSWEIGHT), propose (bool: propose every change).
     * @return stdClass {decisionid, done (int), proposed (int), refused: [{item, reason}], members, flags}
     * @throws refused When the kind is unknown, the note too short, or nothing can be decided.
     */
    public static function apply(
        stdClass $contribution,
        $cm,
        context_module $context,
        array $flagids,
        string $kind,
        string $note,
        int $actorid,
        ?array $allowed,
        array $params = []
    ): stdClass {
        if (!in_array($kind, self::KINDS, true)) {
            throw new refused('err_decision_kind');
        }
        $note = trim($note);
        if (in_array($kind, self::CHANGES, true)) {
            $note = overrides::check_reason($note);
        } else if (\core_text::strlen($note) < flag_store::MINMESSAGE) {
            throw new refused('err_flag_message', flag_store::MINMESSAGE);
        }
        $weight = (float)($params['weight'] ?? 0.5);
        if ($kind === self::LESSWEIGHT && ($weight < overrides::WEIGHT_MIN || $weight > overrides::WEIGHT_MAX)) {
            throw new refused('err_review_weight', (object)['min' => format_float(overrides::WEIGHT_MIN, 1),
                'max' => format_float(overrides::WEIGHT_MAX, 1)]);
        }
        if (in_array($kind, self::CHANGES, true) && !self::can_change($context, $actorid)) {
            throw new refused('err_feature_capability');
        }
        $propose = in_array($kind, self::CHANGES, true)
            && (!empty($params['propose']) || overrides::must_propose($context, $actorid));
        return activity_lock::run($contribution, function () use (
            $contribution,
            $cm,
            $context,
            $flagids,
            $kind,
            $note,
            $actorid,
            $allowed,
            $weight,
            $propose
): stdClass {
            global $DB;
            [$flags, $refusedflags] = self::select($contribution, $flagids, $allowed, $kind);
            if (!$flags) {
                $hidden = in_array('err_decision_hidden', $refusedflags, true);
                throw new refused($hidden ? 'err_decision_hidden' : 'err_decision_none');
            }
            // One transaction: an unexpected failure midway leaves nothing of the decision behind.
            $transaction = $DB->start_delegated_transaction();
            try {
                $out = self::apply_locked(
                    $contribution,
                    $cm,
                    $context,
                    $flags,
                    $refusedflags,
                    $kind,
                    $note,
                    $actorid,
                    $allowed,
                    $weight,
                    $propose
                );
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
            return $out;
        }, engine::LOCKWAIT);
    }

    /**
     * The body of apply(), inside the lock and the transaction.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param array $flags The flags the teacher may decide, by id.
     * @param array $refusedflags The others, id => reason string identifier.
     * @param string $kind One of KINDS.
     * @param string $note The note.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @param float $weight The weight (LESSWEIGHT).
     * @param bool $propose Whether every change is a proposal.
     * @return stdClass As apply().
     */
    protected static function apply_locked(
        stdClass $contribution,
        $cm,
        context_module $context,
        array $flags,
        array $refusedflags,
        string $kind,
        string $note,
        int $actorid,
        ?array $allowed,
        float $weight,
        bool $propose
    ): stdClass {
        global $DB;
        $members = self::members($contribution, $cm, $flags, $kind, $allowed);
        $now = time();
        $decision = (object)['contributionid' => $contribution->id, 'kind' => $kind, 'groupid' => 0,
            'members' => json_encode($members), 'flags' => json_encode(array_keys($flags)), 'params' => null,
            'note' => $note, 'status' => self::APPLIED, 'userid' => $actorid, 'timecreated' => $now,
            'undoneby' => 0, 'timeundone' => 0];
        $decision->id = $DB->insert_record('contribution_decision', $decision);
        $out = (object)['decisionid' => (int)$decision->id, 'done' => 0, 'proposed' => 0, 'refused' => [],
            'members' => $members, 'flags' => array_keys($flags)];
        foreach ($refusedflags as $flagid => $reason) {
            $out->refused[] = (object)['item' => get_string('decision_item_flag', 'mod_contribution', $flagid),
                'reason' => get_string($reason, 'mod_contribution')];
        }
        if (in_array($kind, self::CHANGES, true)) {
            self::change(
                $contribution,
                $cm,
                $context,
                $flags,
                $members,
                $kind,
                $note,
                $actorid,
                $allowed,
                $weight,
                $propose,
                $out
            );
        } else if ($kind === self::MESSAGE) {
            self::message($contribution, $cm, $flags, $members, $note, $actorid, $allowed, $out);
        } else {
            $out->done = count($flags);
        }
        // Every flag decided records the decision, with the same note and decider.
        foreach ($flags as $flag) {
            $entry = ['action' => self::ACTION, 'kind' => $kind, 'decision' => (int)$decision->id, 'userid' => $actorid,
                'time' => $now, 'note' => $note, 'count' => $out->done + $out->proposed];
            $fields = [];
            if ($kind === self::DISMISS) {
                $fields = ['status' => runner::DISMISSED, 'note' => $note, 'reviewedby' => $actorid, 'timereviewed' => $now];
            } else if ($kind !== self::MESSAGE && $flag->status === runner::OPEN && ($out->done || $out->proposed)) {
                $fields = ['status' => runner::ACTIONED, 'note' => $note, 'reviewedby' => $actorid, 'timereviewed' => $now];
            }
            flag_store::record_action($flag, $entry, $fields);
        }
        $decision->params = json_encode(['done' => $out->done, 'proposed' => $out->proposed,
            'refused' => count($out->refused), 'weight' => $kind === self::LESSWEIGHT ? $weight : null, 'propose' => $propose]);
        $DB->set_field('contribution_decision', 'params', $decision->params, ['id' => $decision->id]);
        // Dismissed flags no longer link students.
        clusters::rebuild($contribution);
        self::logged($decision, $context, $out);
        return $out;
    }

    /**
     * The clusters of a selection of flags: the selected flags joined where they share a student, so that a decision on
     * several clusters acts on each one's ratings of each other, never across them.
     *
     * @param array $flags The flags, by id.
     * @return array[] Lists of flags (by id), one per cluster.
     */
    public static function components(array $flags): array {
        $parent = [];
        $find = function (int $x) use (&$parent): int {
            while ($parent[$x] !== $x) {
                $parent[$x] = $parent[$parent[$x]];
                $x = $parent[$x];
            }
            return $x;
        };
        $owner = [];
        foreach ($flags as $flagid => $flag) {
            $parent[(int)$flagid] = $parent[(int)$flagid] ?? (int)$flagid;
            foreach (array_map('intval', json_decode((string)$flag->subjects, true) ?: []) as $userid) {
                if (!isset($owner[$userid])) {
                    $owner[$userid] = (int)$flagid;
                    continue;
                }
                $a = $find((int)$flagid);
                $b = $find($owner[$userid]);
                if ($a !== $b) {
                    $parent[max($a, $b)] = min($a, $b);
                }
            }
        }
        $out = [];
        foreach ($flags as $flagid => $flag) {
            $out[$find((int)$flagid)][(int)$flagid] = $flag;
        }
        ksort($out);
        return array_values($out);
    }

    /**
     * Whether a teacher may change or propose changes of results, for every group.
     *
     * @param context_module $context The activity's context.
     * @param int $userid The teacher.
     * @return bool
     */
    public static function can_change(context_module $context, int $userid): bool {
        return has_any_capability(['mod/contribution:approveoverride', 'mod/contribution:proposeoverride'], $context, $userid)
            && features::can_see_all_results($context, $userid);
    }

    /**
     * The changes of results of a decision, each through the review's overrides and checked on its own; the teams
     * worked out again once at the end.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param array $flags The flags.
     * @param int[] $members The members.
     * @param string $kind The decision.
     * @param string $note The reason.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @param float $weight The weight (LESSWEIGHT).
     * @param bool $propose Whether every change is a proposal.
     * @param stdClass $out The result, filled in.
     * @return void
     */
    protected static function change(
        stdClass $contribution,
        $cm,
        context_module $context,
        array $flags,
        array $members,
        string $kind,
        string $note,
        int $actorid,
        ?array $allowed,
        float $weight,
        bool $propose,
        stdClass $out
    ): void {
        $names = flag_store::user_names($members);
        // What the page may name: in a round hidden from the teachers too no rater, here neither.
        $rounds = round_manager::get_rounds((int)$contribution->id);
        $readable = array_flip(flag_store::named($flags, $rounds));
        $items = [];
        if ($kind === self::REVIEWFACTOR) {
            foreach ($members as $userid) {
                $items[] = (object)['userid' => $userid, 'label' => isset($readable[$userid]) ? ($names[$userid] ?? '-')
                    : get_string('decision_item_unnamed', 'mod_contribution')];
            }
        } else {
            // Each cluster of the selection on its own: its members' ratings (of each other, or all of them) in its own
            // flags' rounds; a rating two clusters reach is acted on once.
            $ratings = [];
            foreach (self::components($flags) as $cluster) {
                foreach (self::ratings($cluster, clusters::members($cluster), $kind === self::EXCLUDEMUTUAL) as $rating) {
                    $ratings[$rating->roundid . ':' . $rating->raterid . ':' . $rating->rateeid] = $rating;
                }
            }
            $names += flag_store::user_names(array_column($ratings, 'rateeid'));
            foreach ($ratings as $rating) {
                $items[] = (object)['userid' => $rating->rateeid, 'roundid' => $rating->roundid, 'raterid' => $rating->raterid,
                    'label' => get_string('decision_item_rating', 'mod_contribution', (object)[
                        'rater' => itemised::hidden($rounds[$rating->roundid])
                            ? details::rater_label($rounds[$rating->roundid], $rating->rateeid, $rating->raterid)
                            : ($names[$rating->raterid] ?? '-'),
                        'person' => $names[$rating->rateeid] ?? '-'])];
            }
        }
        overrides::$decisionid = (int)$out->decisionid;
        overrides::defer();
        try {
            foreach ($items as $item) {
                $reason = features::refusal('override', $contribution, $cm, $context, $actorid, null, $item->userid);
                if ($reason !== null) {
                    $out->refused[] = (object)['item' => $item->label, 'reason' => get_string($reason, 'mod_contribution')];
                    continue;
                }
                // The note is the reason of the changes to the members' results only; a member's rating of someone
                // outside the cluster changes that person's result with a neutral reason, which names nobody.
                $why = in_array((int)$item->userid, $members, true) ? $note
                    : get_string('decision_reason_others', 'mod_contribution');
                try {
                    if ($kind === self::REVIEWFACTOR) {
                        overrides::set_review_factor($contribution, $item->userid, true, $why, $actorid, $allowed, $propose);
                    } else if ($kind === self::LESSWEIGHT) {
                        overrides::set_rater_weight(
                            $contribution,
                            $item->userid,
                            $item->roundid,
                            $item->raterid,
                            $weight,
                            $why,
                            $actorid,
                            $allowed,
                            $propose
                        );
                    } else {
                        overrides::exclude_rating(
                            $contribution,
                            $item->userid,
                            $item->roundid,
                            $item->raterid,
                            true,
                            $why,
                            $actorid,
                            $allowed,
                            $propose
                        );
                    }
                } catch (refused $e) {
                    $out->refused[] = (object)['item' => $item->label, 'reason' => $e->getMessage()];
                    continue;
                }
                if ($propose) {
                    $out->proposed++;
                } else {
                    $out->done++;
                }
            }
        } finally {
            overrides::$decisionid = 0;
            overrides::flush($contribution, $actorid);
        }
    }

    /**
     * The message of a decision: the teacher's words to each member the teacher may write to, once.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param array $flags The flags.
     * @param int[] $members The members.
     * @param string $note The words.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @param stdClass $out The result, filled in.
     * @return void
     */
    protected static function message(
        stdClass $contribution,
        $cm,
        array $flags,
        array $members,
        string $note,
        int $actorid,
        ?array $allowed,
        stdClass $out
    ): void {
        global $DB;
        $reachable = [];
        foreach ($flags as $flag) {
            $round = $DB->get_record('contribution_round', ['id' => $flag->roundid], '*', MUST_EXIST);
            foreach (flag_store::recipients($cm, $flag, $round, $allowed) as $userid) {
                $reachable[$userid] = $userid;
            }
        }
        $from = \core_user::get_user($actorid, '*', MUST_EXIST);
        $names = flag_store::user_names($members);
        // By name unless only a hidden rater could be meant: in such a round the whole team is written to.
        $rounds = round_manager::get_rounds((int)$contribution->id);
        $readable = array_flip(flag_store::named($flags, $rounds));
        foreach (array_filter($flags, fn($flag) => itemised::guards($rounds[(int)$flag->roundid])) as $flag) {
            $readable += array_flip(flag_store::recipients($cm, $flag, $rounds[(int)$flag->roundid], $allowed));
        }
        foreach ($members as $userid) {
            $user = isset($reachable[$userid]) ? \core_user::get_user($userid) : null;
            if ($user && flag_store::send_message($contribution, $cm, $from, $user, $note)) {
                $out->done++;
            } else {
                $out->refused[] = (object)['item' => isset($readable[$userid]) ? ($names[$userid] ?? '-')
                    : get_string('decision_item_unnamed', 'mod_contribution'),
                    'reason' => get_string('err_flag_message_nobody', 'mod_contribution')];
            }
        }
    }

    /**
     * Undoes a decision as one step: every change it made that is still in effect is taken away by a new row ("Undone:
     * " and the note), its proposals still waiting are withdrawn by whoever undoes it, its flags go back to open (those
     * it decided and nobody changed since), and the decision is marked undone.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $decisionid The decision.
     * @param string $note Why it is undone.
     * @param int $actorid Who.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @return stdClass {undone (int), withdrawn (int), refused (an empty list), flags (int)}
     * @throws refused When the decision is not one in effect of this activity, the note is too short, or any part of it
     *     cannot be undone by this teacher.
     */
    public static function undo(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $decisionid,
        string $note,
        int $actorid,
        ?array $allowed
    ): stdClass {
        $note = overrides::check_reason($note);
        return activity_lock::run($contribution, function () use (
            $contribution,
            $cm,
            $context,
            $decisionid,
            $note,
            $actorid,
            $allowed
): stdClass {
            global $DB;
            $decision = $DB->get_record('contribution_decision', ['id' => $decisionid, 'contributionid' => $contribution->id,
                'status' => self::APPLIED]);
            if (!$decision) {
                throw new refused('err_decision_notfound');
            }
            $rows = $DB->get_records_select(
                'contribution_override',
                'decisionid = :d AND status IN (:a, :p)',
                ['d' => $decisionid, 'a' => overrides::APPLIED, 'p' => overrides::PROPOSED],
                'id'
            );
            $flags = self::undo_check($contribution, $cm, $context, $decision, $rows, $actorid, $allowed);
            $transaction = $DB->start_delegated_transaction();
            try {
                $out = self::undo_locked($contribution, $context, $decision, $rows, $flags, $note, $actorid, $allowed);
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
            return $out;
        }, engine::LOCKWAIT);
    }

    /**
     * Whether a teacher may undo a decision as a whole, checked before anything changes: the rights to make its changes
     * directly, and every flag, team and person of it within the teacher's groups and open to a change.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param stdClass $decision The decision.
     * @param stdClass[] $rows Its overrides in effect or waiting.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @return stdClass[] The decision's flags that still exist, by id.
     * @throws refused When any part cannot be undone by this teacher.
     */
    protected static function undo_check(
        stdClass $contribution,
        $cm,
        context_module $context,
        stdClass $decision,
        array $rows,
        int $actorid,
        ?array $allowed
    ): array {
        global $DB;
        $applied = array_filter($rows, fn($row) => $row->status === overrides::APPLIED);
        if ($applied && !self::can_change($context, $actorid)) {
            throw new refused('err_feature_capability');
        }
        if ($applied && overrides::must_propose($context, $actorid)) {
            throw new refused('err_decision_undo_propose');
        }
        if (
            $rows && !$applied && (int)$decision->userid !== $actorid
                && !has_capability('mod/contribution:approveoverride', $context, $actorid)
        ) {
            // A decision that only proposed: undone by withdrawing its proposals, by the teacher who proposed them or
            // one who may approve them, under the four-eyes rule too.
            throw new refused('err_decision_undo_notproposer');
        }
        $team = (int)$decision->groupid;
        if ($allowed !== null && $team && !in_array($team, array_map('intval', $allowed), true)) {
            throw new refused('err_groupslimited');
        }
        $refusals = [];
        $flags = [];
        foreach (json_decode((string)$decision->flags, true) ?: [] as $flagid) {
            // The decision's own flags, whatever their round's state now (opened again).
            $flag = $DB->get_record_sql(
                "SELECT f.*
                   FROM {contribution_flag} f
                   JOIN {contribution_round} r ON r.id = f.roundid
                  WHERE f.id = :id AND r.contributionid = :contributionid",
                ['id' => (int)$flagid, 'contributionid' => $contribution->id]
            );
            if (!$flag) {
                continue;
            }
            if ($allowed !== null && !in_array((int)$flag->groupid, array_map('intval', $allowed), true)) {
                // A flag of another group stays as it is: the whole decision then stays.
                $refusals[] = get_string('decision_item_flag', 'mod_contribution', (int)$flagid) . ': '
                    . get_string('err_groupslimited', 'mod_contribution');
                continue;
            }
            $flags[(int)$flagid] = $flag;
        }
        $names = flag_store::user_names(array_map(fn($r) => (int)$r->userid, $rows));
        foreach ($rows as $row) {
            if (self::rater_gone($row)) {
                // The rater's ratings went at a data request: nothing of this change is left to take back.
                continue;
            }
            if (
                $row->status === overrides::APPLIED
                    && overrides::tells_a_rating($contribution, (string)$row->target, (int)$row->roundid)
            ) {
                // Made before release 1.0.5 in a round hidden from the teachers too: it stays in force.
                $refusals[] = ($names[(int)$row->userid] ?? '-') . ': ' . get_string('err_review_onerater', 'mod_contribution');
                continue;
            }
            $final = overrides::final_result($contribution, (int)$row->userid);
            if ($row->status === overrides::PROPOSED) {
                // Withdrawing a proposal changes no result: only the teacher's groups apply, as on the review page.
                $outside = $allowed !== null && (!$final || !in_array((int)$final->groupid, array_map('intval', $allowed), true));
                $reason = $outside ? 'err_groupslimited' : null;
            } else {
                $reason = features::refusal('override', $contribution, $cm, $context, $actorid, null, (int)$row->userid)
                    ?? overrides::refusal($final, $allowed);
            }
            if ($reason !== null) {
                $refusals[] = ($names[(int)$row->userid] ?? '-') . ': ' . get_string($reason, 'mod_contribution');
            }
        }
        if ($refusals) {
            throw new refused('err_decision_undo_partial', implode('; ', array_unique($refusals)));
        }
        return $flags;
    }

    /**
     * The body of undo(), inside the lock and the transaction, once undo_check() passed.
     *
     * @param stdClass $contribution The activity.
     * @param context_module $context The activity's context.
     * @param stdClass $decision The decision.
     * @param stdClass[] $rows Its overrides in effect or waiting.
     * @param stdClass[] $flags Its flags, by id.
     * @param string $note Why it is undone.
     * @param int $actorid Who.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @return stdClass As undo().
     */
    protected static function undo_locked(
        stdClass $contribution,
        context_module $context,
        stdClass $decision,
        array $rows,
        array $flags,
        string $note,
        int $actorid,
        ?array $allowed
    ): stdClass {
        global $DB;
        $decisionid = (int)$decision->id;
        $out = (object)['undone' => 0, 'withdrawn' => 0, 'refused' => [], 'flags' => 0, 'skipped' => 0];
        $members = array_map('intval', json_decode((string)$decision->members, true) ?: []);
        $others = get_string('decision_reason_others', 'mod_contribution');
        $neutral = get_string('decision_undone_reason', 'mod_contribution', $others);
        overrides::defer();
        try {
            foreach ($rows as $row) {
                if (self::rater_gone($row)) {
                    // The rater's data were deleted at a data request: their ratings are gone, so is this change's
                    // effect; it is said in the result, not taken back, and its row ends with the decision, so it marks
                    // nobody as overridden and waits for nobody's approval.
                    overrides::retire($contribution, $row);
                    $out->skipped++;
                    continue;
                }
                // The undoing's note only on the members' rows, as the decision's.
                $reason = in_array((int)$row->userid, $members, true)
                    ? get_string('decision_undone_reason', 'mod_contribution', $note) : $neutral;
                if ($row->status === overrides::PROPOSED) {
                    // Withdrawn by whoever undoes the decision, with their note.
                    overrides::withdraw_for_decision($contribution, (int)$row->id, $actorid, $reason, $allowed);
                    $out->withdrawn++;
                } else {
                    self::reverse($contribution, $row, $reason, $actorid, $allowed);
                    $out->undone++;
                }
            }
        } finally {
            overrides::flush($contribution, $actorid);
        }
        $now = time();
        foreach ($flags as $flag) {
            $history = flag_store::history($flag);
            $last = $history ? end($history) : null;
            if (!$last || ($last['decision'] ?? 0) !== $decisionid) {
                continue;
            }
            flag_store::record_action($flag, ['action' => 'undo', 'decision' => $decisionid, 'userid' => $actorid,
                'time' => $now, 'note' => $note], in_array($flag->status, [runner::DISMISSED, runner::ACTIONED], true)
                ? ['status' => runner::OPEN, 'note' => null, 'reviewedby' => 0, 'timereviewed' => 0] : []);
            $out->flags++;
        }
        $DB->update_record('contribution_decision', (object)['id' => $decisionid, 'status' => self::UNDONE,
            'undoneby' => $actorid, 'timeundone' => $now]);
        clusters::rebuild($contribution);
        self::logged(
            $DB->get_record('contribution_decision', ['id' => $decisionid]),
            $context,
            (object)['done' => $out->undone, 'proposed' => 0, 'refused' => []]
        );
        return $out;
    }

    /**
     * Whether a change of a decision concerns a rater whose data a data request deleted (the privacy provider sets the
     * row's rater to 0 and deletes their ratings): a rating left out or given less weight that no longer exists.
     *
     * @param stdClass $row The override.
     * @return bool
     */
    protected static function rater_gone(stdClass $row): bool {
        return in_array($row->target, [overrides::EXCLUDE, overrides::WEIGHT], true) && (int)$row->targetref === 0;
    }

    /**
     * Takes away one change a decision made, as the review would.
     *
     * @param stdClass $contribution The activity.
     * @param stdClass $row The override in effect.
     * @param string $reason Why.
     * @param int $actorid Who.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @return void
     */
    protected static function reverse(stdClass $contribution, stdClass $row, string $reason, int $actorid, ?array $allowed): void {
        if ($row->target === overrides::EXCLUDE) {
            overrides::exclude_rating(
                $contribution,
                (int)$row->userid,
                (int)$row->roundid,
                (int)$row->targetref,
                false,
                $reason,
                $actorid,
                $allowed
            );
        } else if ($row->target === overrides::WEIGHT) {
            overrides::set_rater_weight(
                $contribution,
                (int)$row->userid,
                (int)$row->roundid,
                (int)$row->targetref,
                null,
                $reason,
                $actorid,
                $allowed
            );
        } else if ($row->target === overrides::GRADE) {
            overrides::remove($contribution, (int)$row->userid, overrides::GRADE, $reason, $actorid, $allowed);
        } else {
            overrides::set_review_factor($contribution, (int)$row->userid, false, $reason, $actorid, $allowed);
        }
    }

    /** @var string A team's factors from the other teams' reviews. */
    const TEAM_REVIEWS = 'teamreviews';
    /** @var string Less weight for a team's flat raters. */
    const TEAM_WEIGHT = 'teamweight';
    /** @var string A teacher mark for each member of a team. */
    const TEAM_MARK = 'teammark';
    /** @var string[] The kinds of a team decision. */
    const TEAM_KINDS = [self::TEAM_REVIEWS, self::TEAM_WEIGHT, self::TEAM_MARK];

    /**
     * Logs a decision made or undone (event decision_made), once its counts are known.
     *
     * @param stdClass $decision The row of contribution_decision (its params and status as stored).
     * @param context_module $context The activity's context.
     * @param stdClass $out {done, proposed, refused (a list)}.
     * @return void
     */
    protected static function logged(stdClass $decision, context_module $context, stdClass $out): void {
        \mod_contribution\event\decision_made::create_from_decision($decision, $context, ['done' => $out->done,
            'proposed' => $out->proposed, 'refused' => count($out->refused)])->trigger();
    }

    /**
     * Whether a group is one of the activity's teams: a group of the activity's course in its team grouping (or any
     * group of the course when the activity names no grouping), as the review page's team chooser lists them.
     *
     * @param stdClass $contribution The activity.
     * @param int $groupid The group.
     * @return bool
     */
    public static function is_team(stdClass $contribution, int $groupid): bool {
        if ($groupid <= 0) {
            return false;
        }
        $teams = groups_get_all_groups((int)$contribution->course, 0, (int)($contribution->teamgrouping ?? 0), 'g.id');
        return isset($teams[$groupid]);
    }

    /**
     * The people of a team: those whose activity result names the team, else its members now.
     *
     * @param stdClass $contribution The activity.
     * @param int $groupid The team.
     * @return int[]
     */
    public static function team_members(stdClass $contribution, int $groupid): array {
        global $DB;
        $ids = array_map('intval', $DB->get_fieldset_select(
            'contribution_result',
            'userid',
            'contributionid = :c AND roundid = 0 AND criterionid = 0 AND groupid = :g',
            ['c' => $contribution->id,
            'g' => $groupid]
        ));
        if (!$ids) {
            $ids = array_map('intval', array_keys(groups_get_members($groupid, 'u.id')));
        }
        sort($ids);
        return $ids;
    }

    /**
     * The flat raters of a team: those an "equal shares" flag names in the team's finished rounds, a flag a teacher
     * dismissed left out (as the clusters), and one of a round that hides its raters from the teachers too.
     *
     * @param stdClass $contribution The activity.
     * @param int $groupid The team.
     * @param bool $named Only the raters a page may name: none from a round hidden from the teachers too.
     * @return int[]
     */
    public static function flat_raters(stdClass $contribution, int $groupid, bool $named = false): array {
        global $DB;
        $out = [];
        $rows = $DB->get_records_sql(
            "SELECT f.id, f.details, r.anonymity, r.roundtype
               FROM {contribution_flag} f
               JOIN {contribution_round} r ON r.id = f.roundid
              WHERE r.contributionid = :c AND f.groupid = :g AND f.checktype = 'flatshares' AND f.status <> :dismissed",
            ['c' => $contribution->id, 'g' => $groupid, 'dismissed' => runner::DISMISSED]
        );
        foreach ($rows as $row) {
            $details = json_decode((string)$row->details, true) ?: [];
            if (isset($details['rater']) && !itemised::guards($row) && !($named && itemised::hidden($row))) {
                $out[(int)$details['rater']] = (int)$details['rater'];
            }
        }
        sort($out);
        return array_values($out);
    }

    /**
     * A decision for one team: its factors from the other teams' reviews, less weight for its flat raters, or a teacher
     * mark for each member; each change through the review's overrides with the note as its reason, recorded as one
     * decision with the team, undone as one.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $groupid The team.
     * @param string $kind One of TEAM_KINDS.
     * @param string $note The reason.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @param array $params weight (TEAM_WEIGHT); marks: userid => grade (TEAM_MARK); propose.
     * @return stdClass {decisionid, done, proposed, refused, members}
     * @throws refused When the kind is unknown, the note too short, the teacher may not change results, or the team is
     *     not one the teacher sees.
     */
    public static function apply_team(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $groupid,
        string $kind,
        string $note,
        int $actorid,
        ?array $allowed,
        array $params = []
    ): stdClass {
        if (!in_array($kind, self::TEAM_KINDS, true)) {
            throw new refused('err_decision_kind');
        }
        $note = overrides::check_reason($note);
        if (!self::can_change($context, $actorid)) {
            throw new refused('err_feature_capability');
        }
        if ($allowed !== null && !in_array($groupid, array_map('intval', $allowed), true)) {
            throw new refused('err_groupslimited');
        }
        if (!self::is_team($contribution, $groupid)) {
            throw new refused('err_decision_noteam');
        }
        $weight = (float)($params['weight'] ?? 0.5);
        if ($kind === self::TEAM_WEIGHT && ($weight < overrides::WEIGHT_MIN || $weight > overrides::WEIGHT_MAX)) {
            throw new refused('err_review_weight', (object)['min' => format_float(overrides::WEIGHT_MIN, 1),
                'max' => format_float(overrides::WEIGHT_MAX, 1)]);
        }
        if (
            $kind === self::TEAM_WEIGHT && !self::team_rounds($contribution, $groupid)
                && self::team_rounds($contribution, $groupid, true)
        ) {
            throw new refused('err_review_onerater');
        }
        $propose = !empty($params['propose']) || overrides::must_propose($context, $actorid);
        return activity_lock::run($contribution, function () use (
            $contribution,
            $cm,
            $context,
            $groupid,
            $kind,
            $note,
            $actorid,
            $allowed,
            $weight,
            $params,
            $propose
): stdClass {
            global $DB;
            // One transaction, as a decision on flags.
            $transaction = $DB->start_delegated_transaction();
            try {
                $out = self::apply_team_locked(
                    $contribution,
                    $cm,
                    $context,
                    $groupid,
                    $kind,
                    $note,
                    $actorid,
                    $allowed,
                    $weight,
                    $params,
                    $propose
                );
                $transaction->allow_commit();
            } catch (\Throwable $e) {
                $transaction->rollback($e);
            }
            return $out;
        }, engine::LOCKWAIT);
    }

    /**
     * The body of apply_team(), inside the lock and the transaction.
     *
     * @param stdClass $contribution The activity.
     * @param \cm_info|stdClass $cm The course module.
     * @param context_module $context The activity's context.
     * @param int $groupid The team.
     * @param string $kind One of TEAM_KINDS.
     * @param string $note The reason.
     * @param int $actorid The teacher.
     * @param int[]|null $allowed The teacher's groups, or null.
     * @param float $weight The weight (TEAM_WEIGHT).
     * @param array $params marks (TEAM_MARK).
     * @param bool $propose Whether every change is a proposal.
     * @return stdClass As apply_team().
     */
    protected static function apply_team_locked(
        stdClass $contribution,
        $cm,
        context_module $context,
        int $groupid,
        string $kind,
        string $note,
        int $actorid,
        ?array $allowed,
        float $weight,
        array $params,
        bool $propose
    ): stdClass {
        global $DB;
        $members = self::team_members($contribution, $groupid);
        $decision = (object)['contributionid' => $contribution->id, 'kind' => $kind, 'groupid' => $groupid,
            'members' => json_encode($members), 'flags' => '[]', 'params' => null, 'note' => $note,
            'status' => self::APPLIED, 'userid' => $actorid, 'timecreated' => time(), 'undoneby' => 0, 'timeundone' => 0];
        $decision->id = $DB->insert_record('contribution_decision', $decision);
        $out = (object)['decisionid' => (int)$decision->id, 'done' => 0, 'proposed' => 0, 'refused' => [],
            'members' => $members, 'flags' => []];
        $names = flag_store::user_names($members);
        $items = [];
        if ($kind === self::TEAM_WEIGHT) {
            $flat = self::flat_raters($contribution, $groupid);
            foreach (self::ratings(self::team_rounds($contribution, $groupid), $flat, false) as $rating) {
                if (in_array($rating->rateeid, $members, true)) {
                    $items[] = (object)['userid' => $rating->rateeid, 'roundid' => $rating->roundid,
                        'raterid' => $rating->raterid, 'label' => get_string(
                            'decision_item_rating',
                            'mod_contribution',
                            (object)['rater' => flag_store::user_names([$rating->raterid])[$rating->raterid] ?? '-',
                            'person' => $names[$rating->rateeid] ?? '-']
                        )];
                }
            }
        } else {
            foreach ($members as $userid) {
                $mark = $params['marks'][$userid] ?? null;
                if ($kind === self::TEAM_MARK && ($mark === null || $mark === '')) {
                    continue;
                }
                $items[] = (object)['userid' => $userid, 'label' => $names[$userid] ?? '-', 'mark' => $mark];
            }
        }
        overrides::$decisionid = (int)$decision->id;
        overrides::defer();
        try {
            foreach ($items as $item) {
                if (
                    ($reason = features::refusal('override', $contribution, $cm, $context, $actorid, null, $item->userid))
                        !== null
                ) {
                    $out->refused[] = (object)['item' => $item->label, 'reason' => get_string($reason, 'mod_contribution')];
                    continue;
                }
                try {
                    if ($kind === self::TEAM_REVIEWS) {
                        overrides::set_review_factor($contribution, $item->userid, true, $note, $actorid, $allowed, $propose);
                    } else if ($kind === self::TEAM_WEIGHT) {
                        overrides::set_rater_weight(
                            $contribution,
                            $item->userid,
                            $item->roundid,
                            $item->raterid,
                            $weight,
                            $note,
                            $actorid,
                            $allowed,
                            $propose
                        );
                    } else {
                        overrides::set_grade(
                            $contribution,
                            $item->userid,
                            (float)$item->mark,
                            $note,
                            $actorid,
                            $allowed,
                            $propose
                        );
                    }
                } catch (refused $e) {
                    $out->refused[] = (object)['item' => $item->label, 'reason' => $e->getMessage()];
                    continue;
                }
                if ($propose) {
                    $out->proposed++;
                } else {
                    $out->done++;
                }
            }
        } finally {
            overrides::$decisionid = 0;
            overrides::flush($contribution, $actorid);
        }
        $DB->set_field('contribution_decision', 'params', json_encode(['done' => $out->done, 'proposed' => $out->proposed,
            'refused' => count($out->refused), 'weight' => $kind === self::TEAM_WEIGHT ? $weight : null,
            'propose' => $propose]), ['id' => $decision->id]);
        self::logged($decision, $context, $out);
        return $out;
    }

    /**
     * The finished within-team rounds that rated a team, as flag-like items {roundid} for ratings(): those in which one
     * rater's ratings may be weighed, or those that hide their raters from the teachers too, in which none may.
     *
     * @param stdClass $contribution The activity.
     * @param int $groupid The team.
     * @param bool $hidden Whether to give the rounds that hide their raters from the teachers too.
     * @return stdClass[] Items {roundid, name}.
     */
    public static function team_rounds(stdClass $contribution, int $groupid, bool $hidden = false): array {
        global $DB;
        $out = [];
        foreach (round_manager::get_rounds((int)$contribution->id) as $round) {
            if (
                engine::finished($round) && round_manager::get_type($round->roundtype)->rates_own_team()
                    && itemised::guards($round) === $hidden && $DB->record_exists('contribution_allocation', [
                    'roundid' => $round->id, 'rateegroupid' => $groupid])
            ) {
                $out[] = (object)['roundid' => (int)$round->id, 'name' => (string)$round->name];
            }
        }
        return $out;
    }

    /**
     * The decisions of an activity, newest first, for the flags page.
     *
     * @param stdClass $contribution The activity.
     * @param int $limit How many.
     * @return stdClass[]
     */
    public static function recent(stdClass $contribution, int $limit = 20): array {
        global $DB;
        return array_values($DB->get_records(
            'contribution_decision',
            ['contributionid' => $contribution->id],
            'timecreated DESC, id DESC',
            '*',
            0,
            $limit
        ));
    }
}
