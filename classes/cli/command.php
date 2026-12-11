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

use context_module;
use mod_contribution\local\refused;
use mod_contribution\local\round\round_manager;
use stdClass;

/**
 * Base of the plugin's command-line commands (the owner's requirement O3: class first, command line
 * next, page last).
 *
 * A command is a thin class over the plugin's own classes: it reads options, calls one class method
 * per action and reports the result as text or, with --json, as JSON. The scripts in cli/ only parse
 * the arguments and call run(). Exit codes: 0 done, 1 refused (the reason is printed), 2 wrong use
 * (unknown action, missing or bad option). Every command takes --action, --help and --json, and
 * --asuser: the user (id or username) the command acts as. It is required: the command checks that
 * user's capabilities and, in a separate-groups activity, limits them to their own groups, and the
 * logs name them, as the owner's rule that scripts act as the requesting teacher asks (review pass 2,
 * O-4). The site administrator is used only when named.
 *
 * Every command also requires --operator (SPEC 21.3): the person at the keyboard, an active account that holds, in the
 * activity's context (the course's for teams.php), a capability the action needs (operator_capabilities()). A missing
 * or unauthorised operator is refused before anything of the activity is read or written. Once authorised, the
 * operator becomes the user and, when --asuser is someone else, logs in as them through core's own "log in as"
 * (probe P-1: on 4.5, 5.2 and 5.3 the standard log's realuserid is then the operator for every event of the run,
 * SPEC 21.4); the event command_run records the command, the action, both people, the system account and host the
 * script ran under and the outcome. The user before the run is put back when it ends.
 *
 * @package    mod_contribution
 * @copyright  2026 jsp <plugins@resources4moodle.icu>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class command {
    /** @var int Done. */
    const EXIT_OK = 0;
    /** @var int The plugin refused the operation. */
    const EXIT_REFUSED = 1;
    /** @var int Wrong use of the command. */
    const EXIT_USAGE = 2;

    /** @var string[] Output lines. */
    protected $output = [];

    /** @var \stdClass|null The user the command acts as (--asuser). */
    protected $user = null;

    /** @var \stdClass|null The person at the keyboard (--operator, SPEC 21.3). */
    protected $operator = null;

    /** @var string The system account the script runs under. */
    protected $sysuser = '';

    /** @var string The host the script runs on. */
    protected $host = '';

    /** @var string The reason given for an entry on a student's behalf, for the run's event ('' for none). */
    protected $runreason = '';

    /**
     * The capabilities the operator must hold for an action, any of which will do (SPEC 21.3): the capabilities the
     * action itself asks of --asuser, or for an entry on a student's behalf mod/contribution:enteronbehalf.
     *
     * @param string $action The action.
     * @return string[]
     */
    abstract public function operator_capabilities(string $action): array;

    /**
     * Whether the command's actions are entries on a student's behalf (SPEC 21.1): cli/rating.php and cli/statement.php.
     *
     * @return bool
     */
    public function on_behalf(): bool {
        return false;
    }

    /**
     * The context the operator is checked in: the activity's (--cmid), or the course's for a command of the course.
     *
     * @param array $options The options.
     * @return \context
     * @throws refused When there is no such activity.
     */
    protected function operator_context(array $options): \context {
        $cmid = (int)($options['cmid'] ?? 0);
        $cm = $cmid ? get_coursemodule_from_id('contribution', $cmid) : false;
        if (!$cm) {
            throw new refused('err_cli_cmid', $cmid);
        }
        return context_module::instance($cm->id);
    }

    /**
     * The command's name, as in cli/<name>.php.
     *
     * @return string
     */
    abstract public function get_name(): string;

    /**
     * The actions, each with its options: action => option names (required ones end with "!").
     *
     * @return array
     */
    abstract public function get_actions(): array;

    /**
     * Runs one action.
     *
     * @param string $action The action.
     * @param array $options The options.
     * @return mixed The result: arrays and objects of plain values.
     * @throws refused When the plugin refuses, or an option is missing or wrong (err_cli_*).
     */
    abstract protected function execute(string $action, array $options);

    /**
     * Every option the command knows, with defaults, for cli_get_params().
     *
     * @return array name => default
     */
    public function get_option_defaults(): array {
        $out = ['action' => '', 'help' => false, 'json' => false, 'asuser' => null, 'operator' => null];
        foreach ($this->get_actions() as $options) {
            foreach ($options as $option) {
                $out[rtrim($option, '!')] = null;
            }
        }
        return $out;
    }

    /**
     * The help text: the command's description, its actions and their options.
     *
     * @return string
     */
    public function get_help(): string {
        $lines = [get_string('cli_' . $this->get_name() . '_help', 'mod_contribution'), '',
            get_string('cli_actions', 'mod_contribution')];
        foreach ($this->get_actions() as $action => $options) {
            $shown = array_map(fn($o) => str_ends_with($o, '!') ? '--' . rtrim($o, '!') . '=...'
                : '[--' . $o . '=...]', $options);
            $lines[] = '  --action=' . $action . ($shown ? ' ' . implode(' ', $shown) : '');
        }
        $lines[] = '';
        $lines[] = get_string('cli_common', 'mod_contribution');
        if ($this->on_behalf()) {
            $lines[] = '';
            $lines[] = get_string('cli_onbehalf_help', 'mod_contribution');
        }
        return implode("\n", $lines);
    }

    /**
     * Runs the command with parsed options.
     *
     * @param array $options Options, as from cli_get_params().
     * @return int The exit code.
     */
    public function main(array $options): int {
        $this->output = [];
        $json = !empty($options['json']);
        $action = (string)($options['action'] ?? '');
        if (!empty($options['help']) || $action === '') {
            $this->output[] = $this->get_help();
            return !empty($options['help']) ? self::EXIT_OK : self::EXIT_USAGE;
        }
        $actions = $this->get_actions();
        $context = null;
        $outcome = 'error';
        $saved = null;
        $this->runreason = '';
        try {
            if (!isset($actions[$action])) {
                throw new refused('err_cli_action', s($action));
            }
            foreach ($actions[$action] as $option) {
                if (str_ends_with($option, '!') && ($options[rtrim($option, '!')] ?? null) === null) {
                    throw new refused('err_cli_missing', rtrim($option, '!'));
                }
            }
            // Before anything of the activity is read or written (SPEC 21.3): the accounts, the setting of entries on a
            // student's behalf, and the operator's capability in the activity's context.
            $this->user = self::account($options['asuser'] ?? null, 'err_cli_asuser');
            $this->operator = self::account($options['operator'] ?? null, 'err_cli_operator');
            if ($this->on_behalf() && !\mod_contribution\local\onbehalf\entries::enabled()) {
                throw new refused('err_onbehalf_off');
            }
            $context = $this->operator_context($options);
            $this->authorise($action, $context);
            [$this->sysuser, $this->host] = self::where_run();
            $saved = $this->act_as($context);
            $result = $this->execute($action, $options);
            $outcome = 'done';
        } catch (refused $e) {
            $outcome = $e->errorcode;
            $usage = str_starts_with($e->errorcode, 'err_cli_');
            $this->output[] = $json ? json_encode(['error' => $e->errorcode, 'message' => $e->getMessage()])
                : get_string('cli_error', 'mod_contribution', $e->getMessage());
            return $usage ? self::EXIT_USAGE : self::EXIT_REFUSED;
        } finally {
            if ($saved !== null) {
                // Logged while the operator is still logged in as --asuser: the log's real user is the operator.
                \mod_contribution\event\command_run::create_for($context, ['command' => $this->get_name(),
                    'action' => $action, 'operatorid' => (int)$this->operator->id, 'asuserid' => (int)$this->user->id,
                    'sysuser' => $this->sysuser, 'host' => $this->host, 'outcome' => $outcome,
                    'reason' => $this->runreason])->trigger();
                self::restore($saved);
            }
        }
        $this->output[] = $json ? json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
            : self::to_text($result);
        return self::EXIT_OK;
    }

    /**
     * An account named by --asuser or --operator (id or username): an active (not suspended, not deleted), confirmed,
     * local account, not the guest. Required.
     *
     * @param mixed $who The option's value.
     * @param string $error The refusal when it is missing or names no usable account.
     * @return stdClass
     * @throws refused
     */
    protected static function account($who, string $error): stdClass {
        global $CFG, $DB;
        $who = trim((string)($who ?? ''));
        if ($who === '') {
            throw new refused($error);
        }
        $conditions = ['deleted' => 0, 'suspended' => 0, 'confirmed' => 1, 'mnethostid' => $CFG->mnet_localhost_id];
        $user = ctype_digit($who) ? $DB->get_record('user', ['id' => (int)$who] + $conditions)
            : $DB->get_record('user', ['username' => $who] + $conditions);
        if (!$user || isguestuser($user)) {
            throw new refused($error);
        }
        return $user;
    }

    /**
     * Refuses an operator who does not hold, in the context, a capability the action needs; for an entry on a student's
     * behalf, also an operator who is the student.
     *
     * @param string $action The action.
     * @param \context $context The activity's (or the course's) context.
     * @return void
     * @throws refused err_operator_capability, err_onbehalf_self
     */
    protected function authorise(string $action, \context $context): void {
        $capabilities = $this->operator_capabilities($action);
        // An entry on a student's behalf needs the capability given to the operator by a role, even for a site
        // administrator (who otherwise holds every capability): the authorisation is a deliberate act (SPEC 21.2).
        $doanything = !$this->on_behalf();
        $holds = false;
        foreach ($capabilities as $capability) {
            $holds = $holds || has_capability($capability, $context, (int)$this->operator->id, $doanything);
        }
        if (!$holds) {
            throw new refused('err_operator_capability', implode(', ', $capabilities));
        }
        if ($this->on_behalf() && (int)$this->operator->id === (int)$this->user->id) {
            throw new refused('err_onbehalf_self');
        }
    }

    /**
     * The system account and the host the script runs under.
     *
     * @return string[] [account, host]
     */
    public static function where_run(): array {
        $posix = function_exists('posix_getpwuid') && function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid()) : null;
        return [self::system_account($posix ?: null, (string)get_current_user()), (string)gethostname()];
    }

    /**
     * The system account a script runs under: the name the system gives the user running it, else the owner of the
     * script (PHP's get_current_user(), where the system says nothing).
     *
     * @param array|null $posix What posix_getpwuid() gave for the user running the script, or null.
     * @param string $owner The script's owner.
     * @return string
     */
    public static function system_account(?array $posix, string $owner): string {
        $name = (string)($posix['name'] ?? '');
        return $name !== '' ? $name : $owner;
    }

    /**
     * Makes the operator the user and, when --asuser is someone else, logs in as them through core's "log in as" in the
     * course's context (SPEC 21.4), so every event of the run names --asuser with the operator as the real user.
     *
     * @param \context $context The activity's (or the course's) context.
     * @return array What restore() puts back: the user, the session and $_SESSION before the run.
     */
    protected function act_as(\context $context): array {
        global $USER;
        $saved = [clone($USER), $GLOBALS['SESSION'] ?? new stdClass(), $_SESSION ?? []];
        \core\session\manager::set_user(\core_user::get_user((int)$this->operator->id, '*', MUST_EXIST));
        if ((int)$this->operator->id !== (int)$this->user->id) {
            $course = $context->get_course_context(false);
            \core\session\manager::loginas((int)$this->user->id, $course ?: $context, false);
        }
        return $saved;
    }

    /**
     * Puts back the user and the session of before the run (the end of a script ends them anyway; in one process, the
     * next command starts as before).
     *
     * @param array $saved From act_as().
     * @return void
     */
    protected static function restore(array $saved): void {
        [$user, $session, $raw] = $saved;
        $_SESSION = $raw;
        $GLOBALS['SESSION'] = $session;
        $_SESSION['SESSION'] =& $GLOBALS['SESSION'];
        \core\session\manager::set_user($user);
    }

    /**
     * Refuses when the user acting holds none of some capabilities.
     *
     * @param \context $context The context.
     * @param string[] $capabilities The capabilities, any of which will do.
     * @return void
     * @throws refused err_nopermission
     */
    protected function require_any(\context $context, array $capabilities): void {
        if (!has_any_capability($capabilities, $context, (int)$this->user->id)) {
            throw new refused('err_nopermission', implode(', ', $capabilities));
        }
    }

    /**
     * The groups the user acting may see in the activity, or null for all (separate groups).
     *
     * @param \cm_info|\stdClass $cm The course module.
     * @return int[]|null
     */
    protected function allowed($cm): ?array {
        return \mod_contribution\local\group_access::allowed_groups($cm, (int)$this->user->id);
    }

    /**
     * What the last run printed.
     *
     * @return string
     */
    public function get_output(): string {
        return implode("\n", $this->output);
    }

    /**
     * Plain text for a result: one "key: value" line per value, lists numbered, nesting indented.
     *
     * @param mixed $data The result.
     * @param int $depth The indentation.
     * @return string
     */
    public static function to_text($data, int $depth = 0): string {
        $pad = str_repeat('  ', $depth);
        if (!is_array($data) && !is_object($data)) {
            return $pad . self::scalar($data);
        }
        $lines = [];
        foreach ((array)$data as $key => $value) {
            if (is_array($value) || is_object($value)) {
                $lines[] = $pad . $key . ':';
                $lines[] = $value === [] ? $pad . '  -' : self::to_text($value, $depth + 1);
            } else {
                $lines[] = $pad . $key . ': ' . self::scalar($value);
            }
        }
        return implode("\n", $lines);
    }

    /**
     * A plain value as text.
     *
     * @param mixed $value The value.
     * @return string
     */
    protected static function scalar($value): string {
        if ($value === null) {
            return '-';
        }
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }
        return (string)$value;
    }

    /**
     * The activity of a course module id (--cmid).
     *
     * @param array $options The options.
     * @return array [stdClass $contribution, context_module $context, \cm_info $cm]
     * @throws refused When there is no such activity.
     */
    protected function load_activity(array $options): array {
        global $DB;
        $cmid = (int)($options['cmid'] ?? 0);
        $cm = $cmid ? get_coursemodule_from_id('contribution', $cmid) : false;
        if (!$cm) {
            throw new refused('err_cli_cmid', $cmid);
        }
        $contribution = $DB->get_record('contribution', ['id' => $cm->instance], '*', MUST_EXIST);
        return [$contribution, context_module::instance($cm->id), $cm];
    }

    /**
     * A round of the activity (--roundid).
     *
     * @param stdClass $contribution The activity.
     * @param array $options The options.
     * @return stdClass
     * @throws refused When the round is not in the activity.
     */
    protected function load_round(stdClass $contribution, array $options): stdClass {
        global $DB;
        $roundid = (int)($options['roundid'] ?? 0);
        if (!$DB->record_exists('contribution_round', ['id' => $roundid, 'contributionid' => $contribution->id])) {
            throw new refused('err_cli_roundid', $roundid);
        }
        return round_manager::get_round((int)$contribution->id, $roundid);
    }

    /**
     * A JSON option decoded to an array.
     *
     * @param array $options The options.
     * @param string $name The option.
     * @return array
     * @throws refused When it is not a JSON object.
     */
    protected static function json_option(array $options, string $name): array {
        $value = $options[$name] ?? null;
        if ($value === null || $value === '') {
            return [];
        }
        $decoded = json_decode((string)$value, true);
        if (!is_array($decoded)) {
            throw new refused('err_cli_json', $name);
        }
        return $decoded;
    }

    /**
     * Refuses a destructive action without --confirm.
     *
     * @param array $options The options.
     * @return void
     * @throws refused err_cli_confirm.
     */
    protected static function require_confirm(array $options): void {
        if (empty($options['confirm'])) {
            throw new refused('err_cli_confirm');
        }
    }

    /**
     * Runs a command from a script in cli/: parses the arguments, runs the command as the user named by
     * --asuser for the operator named by --operator, prints the result and gives the command's exit code, with which the
     * script exits.
     *
     * @param command $command The command.
     * @param resource|null $stream Where the result is printed: the script's standard output unless another is given.
     * @return int The exit code.
     */
    public static function run(command $command, $stream = null): int {
        $stream = $stream ?? STDOUT;
        [$options, $unrecognised] = cli_get_params($command->get_option_defaults(), ['h' => 'help']);
        if ($unrecognised) {
            cli_writeln(get_string('cliunknowoption', 'admin', implode(PHP_EOL . '  ', $unrecognised)), $stream);
            return self::EXIT_USAGE;
        }
        $code = $command->main($options);
        cli_writeln($command->get_output(), $stream);
        return $code;
    }
}
