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

namespace mod_contribution\local\participation;

use stdClass;

/**
 * A round's required network address (SPEC 22.9, DT-11), as quiz's "Require network address": a comma-separated list
 * of addresses and ranges in the forms core's address_in_subnet() reads, checked against core's getremoteaddr() (which
 * honours the site's getremoteaddrconf; the plugin never reads a forwarding header itself, DECISIONS R103-15).
 *
 * The list of a person comes from participation\dates (the round's, or their overrides': a student's own override wins,
 * among their teams' overrides no restriction beats a list and two lists are joined). An empty list is no restriction.
 * Teachers are never restricted (they do not rate), nor is the command line outside PHPUnit (there is no web address;
 * cli/rating.php and cli/statement.php act on a student's behalf under SPEC 21). The addresses are never shown to students.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class network {
    /** @var string An override's network address follows the round. */
    const ROUND = 'round';
    /** @var string An override lifts the round's network address: no restriction. */
    const NONE = 'none';
    /** @var string An override has its own list. */
    const OWN = 'own';
    /** @var string[] The choices of an override. */
    const MODES = [self::ROUND, self::NONE, self::OWN];

    /** @var int The longest list, in characters (the column's size). */
    const MAXLENGTH = 255;

    /**
     * The items of a list, trimmed, without empty ones.
     *
     * @param string|null $list The list.
     * @return string[]
     */
    public static function items(?string $list): array {
        return array_values(array_filter(array_map('trim', explode(',', (string)$list)), fn($item) => $item !== ''));
    }

    /**
     * A list as it is stored: its items trimmed and joined by ", ".
     *
     * @param string|null $list The list as typed.
     * @return string
     */
    public static function normalise(?string $list): string {
        return implode(', ', self::items($list));
    }

    /**
     * Why a list cannot be used, or null: every item must be one of the forms address_in_subnet() reads (a full
     * address, an IPv4 prefix of one to three parts, a range of the last part, or a block with its mask), and the list
     * must fit its column (DECISIONS R103-17).
     *
     * @param string|null $list The list.
     * @return string|null An error string identifier of mod_contribution.
     */
    public static function refusal(?string $list): ?string {
        if (\core_text::strlen(self::normalise($list)) > self::MAXLENGTH) {
            return 'err_subnet_toolong';
        }
        foreach (self::items($list) as $item) {
            if (!self::valid_item($item)) {
                return 'err_subnet';
            }
        }
        return null;
    }

    /**
     * Whether one item of a list is a form core reads.
     *
     * @param string $item The item.
     * @return bool
     */
    public static function valid_item(string $item): bool {
        if (strpos($item, '/') !== false) {
            [$ip, $mask] = array_pad(explode('/', $item, 2), 2, '');
            $ip = trim($ip);
            $mask = trim($mask);
            if (!preg_match('/^[0-9]{1,3}$/', $mask)) {
                return false;
            }
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                return (int)$mask <= 32;
            }
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) && (int)$mask <= 128;
        }
        if (strpos($item, '-') !== false) {
            $parts = explode('-', $item);
            if (count($parts) !== 2) {
                return false;
            }
            [$start, $end] = array_map('trim', $parts);
            if (filter_var($start, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $last = (int)substr($start, strrpos($start, '.') + 1);
                return preg_match('/^[0-9]{1,3}$/', $end) && (int)$end <= 255 && (int)$end >= $last;
            }
            if (filter_var($start, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
                return (bool)preg_match('/^[0-9a-f]{1,4}$/i', $end);
            }
            return false;
        }
        if (filter_var($item, FILTER_VALIDATE_IP)) {
            return true;
        }
        // An IPv4 prefix: one to three parts, an optional dot at the end ("192.168" or "192.168.").
        if (preg_match('/^([0-9]{1,3})(\.[0-9]{1,3}){0,2}\.?$/', $item)) {
            foreach (explode('.', rtrim($item, '.')) as $part) {
                if ((int)$part > 255) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    /**
     * The address of the person asking, as core reads it (getremoteaddr()), or null when nobody is to be restricted:
     * the command line outside PHPUnit.
     *
     * @return string|null
     */
    public static function address(): ?string {
        if (CLI_SCRIPT && !(defined('PHPUNIT_TEST') && PHPUNIT_TEST)) {
            // @codeCoverageIgnoreStart
            // The command line outside unit tests is never restricted; PHPUnit runs as a unit test, so it cannot reach it.
            return null;
            // @codeCoverageIgnoreEnd
        }
        $address = getremoteaddr(null);
        return $address === null ? '' : (string)$address;
    }

    /**
     * Whether an address is allowed by a list: an empty list allows everyone; the command line is never refused.
     *
     * @param string|null $list The list ('' or null: no restriction).
     * @param string|null $address The address (the person asking when not given).
     * @return bool
     */
    public static function allows(?string $list, ?string $address = null): bool {
        if (!self::items($list)) {
            return true;
        }
        $address = $address ?? self::address();
        if ($address === null) {
            // @codeCoverageIgnoreStart
            // The command line outside unit tests (address() above): never restricted; PHPUnit cannot reach it.
            return true;
            // @codeCoverageIgnoreEnd
        }
        return $address !== '' && address_in_subnet($address, self::normalise($list));
    }

    /**
     * Whether a person may rate in a round from where they are: their own list (participation\dates gives it as
     * "subnet") allows the address of the person asking.
     *
     * @param stdClass $dates The person's dates (dates::for_user(), with subnet).
     * @param string|null $address The address (the person asking when not given).
     * @return bool
     */
    public static function allows_dates(stdClass $dates, ?string $address = null): bool {
        return self::allows((string)($dates->subnet ?? ''), $address);
    }

    /**
     * Whether a person may write their contribution statement from where they are (DECISIONS R103-16, F-8): it is read
     * in the cross-team rounds, so every cross-team round the person can rate in now (open for them: rating_open()) must
     * allow their address (its own list, or their overrides'). A round still draft or planned, or finished for them,
     * restricts nothing.
     *
     * @param stdClass $contribution The activity.
     * @param int $userid The person.
     * @param string|null $address The address (the person asking when not given).
     * @return bool
     */
    public static function statement_allows(stdClass $contribution, int $userid, ?string $address = null): bool {
        foreach (\mod_contribution\local\round\round_manager::get_rounds((int)$contribution->id) as $round) {
            if ($round->roundtype !== 'crossteam' || empty($round->enabled)) {
                continue;
            }
            $dates = dates::for_user($round, $userid);
            if (dates::rating_open($round, $dates) && !self::allows_dates($dates, $address)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The list a person has in a round from the round's list and their overrides (SPEC 22.9 (b)): their own override,
     * when it does not follow the round (none: no restriction; own: its list); else among their teams' overrides that do
     * not follow the round, no restriction beats a list and two lists are joined; else the round's.
     *
     * @param string $roundlist The round's list.
     * @param stdClass|null $own The person's own override, or null.
     * @param stdClass[] $teams The overrides of their teams.
     * @return array [list, source]: source 'user', 'group' or null (the round's).
     */
    public static function effective(string $roundlist, ?stdClass $own, array $teams): array {
        if ($own && in_array((string)($own->subnetmode ?? self::ROUND), [self::NONE, self::OWN], true)) {
            return [$own->subnetmode === self::NONE ? '' : self::normalise((string)$own->subnet), 'user'];
        }
        $lists = [];
        $found = false;
        foreach ($teams as $team) {
            $mode = (string)($team->subnetmode ?? self::ROUND);
            if ($mode === self::NONE) {
                return ['', 'group'];
            }
            if ($mode === self::OWN) {
                $found = true;
                $lists = array_merge($lists, self::items((string)$team->subnet));
            }
        }
        if ($found) {
            return [implode(', ', array_values(array_unique($lists))), 'group'];
        }
        return [self::normalise($roundlist), null];
    }
}
