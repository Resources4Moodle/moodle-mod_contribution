# Contribution 360 (`mod_contribution`)

A Moodle activity in which students rate each other's contribution to group work. The ratings raise or lower each
person's share of the team grade, and everyone gets feedback from team-mates, other teams and the team lead. Who rates
whom is set by rules, and an activity can have several rounds.

## Status

**Stable: release 1.0.6.** Tested on Moodle 4.5 with PHP 8.1 and on Moodle 5.2 and 5.3 with PHP 8.4, each with
PostgreSQL and MySQL; Moodle 5.0 and 5.1 lie within the supported range but were not tested. The main pages pass
Moodle's automated accessibility checks.

Release 1.0.6 is release 1.0.5 under a new number: what the plugin does is the same, and where these pages say
1.0.5 they name the release in which a rule began.

Release 1.0.5 makes hidden raters certain to stay hidden, stops teams from giving everyone the same out of kindness,
and explains every number in plain words. **The upgrade changes no stored result, grade or alias**, and a round keeps the
rules it was made with until a teacher asks for the current ones; "Upgrading to 1.0.5" below names the four exceptions.

Not yet in this release: web services for the Moodle app (the app opens the activity in its browser), teacher reports,
and a full accessibility review beyond the automated checks.

## Requirements

- Moodle 4.5 LTS to 5.3, PHP 8.1 or later as the Moodle version asks, PostgreSQL or MySQL.
- Optional: the Curriculum Store plugin (`tool_curriculumstore`), for outcome tags.

## Installation

**From a ZIP**: Site administration > *Plugins* > *Install plugins*; upload the ZIP (its one top-level folder is
`contribution`) and follow the prompt.

**By hand**: put this folder at `mod/contribution` (`public/mod/contribution` on Moodle 5.1 and later) and visit Site
administration > *Notifications*, or run `admin/cli/upgrade.php`.

## A first activity, for teachers

1. Put the project teams in a grouping: only its groups become teams. "Create teams..." in the activity's settings
   makes one.
2. Add the activity and choose one of three set-ups: "Simple: the team's mark shared by peer rating", "With reviews by
   other teams", or "Feedback only, no effect on grades". Each says what students will do and see, and you can change
   everything afterwards.
3. On the **Rounds** page set the dates, press "Preview allocation" to see who rates whom, and leave the rest to the round: it opens and
   closes by itself, and reminds students.
4. Type the team grades on the **Results** page (or take them from a linked activity), look at the **Review** page,
   and release.

Every setting has a help text that starts with what it does and when to leave it alone. Every page has "About this
page", with two links: "How the marks are calculated" and "What the words mean".

## What it does

- **Rounds** of four types: within the team, by other teams, one's own view, and by the team lead. A rule table with
  presets decides who rates whom; the preview shows it before a round opens, at any class size.
- **Four ways to rate**: an order, points, an order for each criterion, or a scale for each criterion. New points rounds
  ask for a small spread between the highest and the lowest; new scale rounds do not take the same rating for everyone
  on every criterion. Whoever gives everyone nearly the same says why in one line.
- **The grade**: the team grade times the person's contribution factor (1 is an equal share), kept between a lowest and
  a highest factor. The ratings by other teams can count as a review mark. A teacher can write a formula instead. Only
  released grades reach the gradebook.
- **Students read** what each number means, how their own grade was worked out step by step, their place, a comparison
  of their own view with the others', and the comments. A number is not shown when so few people really rated that it
  would tell who gave it.
- **Not taking part** costs what the round's policy says: penalties for rating late or not at all, a highest factor for
  someone who misses a round, results hidden until one has rated. It never harms the people to be rated. Teachers give
  a student or a team other dates; students ask for more time or to be excused.
- **Checks after each round** look for level ratings, agreements, favours, groups against one person, and teams that take
  turns at the top. They only flag: a teacher decides, for one flag or many at once. An activity can hold back a team's
  results at a release until its flag is decided (off by default).
- **Review**: teachers change a factor or a grade, leave a rating out or give it less weight, each with a reason that is
  recorded; make results final; decide appeals; approve or withhold comments. A site can ask for a second teacher's
  approval of every change.
- **In Moodle**: completion, calendar and timeline, backup and restore, course reset, templates of a set-up for a course or
  the site, outcome tags with the Curriculum Store, privacy.

## Who can see who rated whom

- "Hidden from students" (the default): students never see who rated them; teachers do. "Hidden from students and
  teachers": teachers see each student's result and how many rated, never a single rating, and cannot leave one rater
  out. A new round can choose this only with "Points", whose results do not tell who gave what; with an order or a scale
  they would. Rounds made before release 1.0.5 keep what they have, and tell their raters.
- Once a round has opened, these promises can only become stricter: who sees the raters, who reads the comments, the
  fewest raters for a result and for the feedback.
- A round that hides its raters needs two people who really rated before a number is shown. Raters who did not submit
  never count towards that, although their silence may count as an equal share.
- The minimum number of raters starts at two. Set it to one where one person alone rates several others, such as one
  member of another team for a whole team: that rating then counts, the grade can tell what it was, and the rater reads
  so before rating. In a team of two, what the two give each other changes no grade, whatever the minimum.
- Aliases, random pairs and the order of comments come from a secret of the round and cannot be worked out.
- Nobody can promise more than this: a site administrator, and whoever restores a course backup with user data, can find
  the names; a comment's own words can give its writer away; in a team of two there is only one rater.

## Site settings

Site administration > *Plugins* > *Activity modules* > *Contribution 360*. Each setting's description says what teachers
will see because of it.

- **Defaults for new activities** and **for new rounds**, most of which can be locked or put behind "Show more". The
  ranking methods' defaults (the points' minimum spread, the rule on level ratings) are with the rounds'.
- **Rule presets** and **participation policies**: what teachers can choose, and what each choice fills in.
- **Quality check**, **integrity checks**, **changes of results** (a second teacher's approval), **moderation of
  comments**, **what students do not see until they submit**: each rule on or off, with its limits.
- The largest file of a request, the longest statement, the most people one rater rates, and when old drafts are deleted.
- **Moodle's grade penalties** (Moodle 5.0 and later) and **entries on a student's behalf**.

## Upgrading to 1.0.5

From any earlier release, in one step and in the usual way. What a teacher may want to know:

- Rounds already made keep their rules. A round that has not opened offers "Use the current rules" in its menu and in its
  settings, with a list of what would change.
- A round whose results students have seen, and that counted silent raters towards its minimum number of raters, goes on
  doing so. Its results offer "Use the stricter count", with a preview of who changes and by how much.
- **Exception 1**: every other round, whose results nobody has seen yet, counts only the people who really rated. At the next
  calculation someone with fewer of them than the round's minimum gets what the round does with too few raters.
- **Exception 2**: where raters are hidden, a student whose number rests on one person who really rated reads "Too few
  ratings to show without revealing who gave them" in its place, in older rounds too. Their factor and grade stay as they are.
- **Exception 3**: in a round hidden from students and teachers, older ones too, teachers read results and no single rating, comments and
  flags without names once the round has closed for everyone, and can no longer leave out or weigh one rater's ratings.
- **Exception 4**: with "No ties", a list that no points could fill in with the round's gap can now be handed in, with the largest gap
  that fits it. Every other list is held to what it was held to.
- A script that names people on the command line by plain numbers goes on as before unless somebody has that number as a username (below).
- A site default that nobody had changed takes the new value (the points' minimum spread); a changed or locked one stays.

## The command line

The folder `cli` holds scripts for site administrators, each run as `php mod/contribution/cli/<script>.php --help`
(with `public/` before `mod` on Moodle 5.1 and later), which lists its actions and options. Each script acts as a
named user (`--asuser`), and needs the same capabilities and groups as the page it stands for.

Every script also needs `--operator`: the username or id of the person running it, an active account that holds a
capability the action needs in the activity (in the course, for `teams.php`). It is checked before anything of the
activity is read or written. The script then works through Moodle's own "log in as": every event it causes is logged
with `--asuser` as the user and the operator as the real user, and the event "Command-line script run" records the
script, the action, both people, the system account and host it ran under, and the outcome. An operator who acts as
themselves gives the same name to both options. Digits only (a staff or roll number) are looked up as a username first and as an id
next; where they fit two accounts the script refuses and names both, and `id:123` always means the id.

| script | what it does |
|---|---|
| `rounds.php` | list, show, create, update, copy, move, reorder and delete rounds, apply a preset, take the current rules |
| `lifecycle.php` | open, close or reopen a round (reopening with the new due date and cut-off) |
| `allocation.php` | preview who rates whom, answer membership changes, edit single pairs, choose a primary team |
| `leads.php` | list, set or unset team leads |
| `teams.php` | create teams (a grouping and its groups) at random, from a list or empty |
| `status.php` | the status chips and the next step of an activity or a round |
| `rating.php` | on a student's behalf: show their task, or submit ratings for them (see below) |
| `statement.php` | on a student's behalf: show their contribution statement, or write it for them (see below) |
| `calculate.php` | calculate results (a dry run, or stored), queue the calculation, type team grades, release, take the stricter count |
| `review.php` | review results, change them, mark them as reviewed, make them final and reopen them |
| `participation.php` | statuses, overrides of a round's dates, excusals and requests, reminders, backup raters and cut-offs |
| `tags.php` | the outcome tags of a round and the activity's evidence (with the Curriculum Store) |
| `templates.php` | the templates of an activity's setup: list, save, apply, export, import, rename, delete, share |

## Entering on a student's behalf from the command line

`rating.php` and `statement.php` enter a rating or a contribution statement as a named student, for example from a paper
form. Such an entry speaks for the student, so:

- it is **off by default** (site setting "Entries on a student's behalf from the command line"), and the operator needs
  `mod/contribution:enteronbehalf`, which no role holds until an administrator gives it, not even an administrator's;
- it needs a **reason** and, unless the site says otherwise, a **file as evidence**; it never replaces anything the student
  did;
- it is **recorded for good** with the student, the operator, the system account and host, the reason, the time and the
  evidence; it counts at once and is marked wherever staff or the student see it;
- the **student is told at once** and may dispute it; the teachers who decide appeals keep it or void it.

Example:

    php mod/contribution/cli/rating.php --action=submit --cmid=42 --roundid=7 --asuser=student17 \
        --operator=clerk2 --order="Ana Silva,Ben Okoro" --reason="Paper form handed in during the lab session" \
        --evidence=/home/clerk2/scans/student17-week7.pdf

## Capabilities and who reaches what

Every page, action and web service has one condition (capability, settings and the state of the round); the page
asks it first, and a link to it shows only where it can be used. Someone who opens a page they may not use, or an
address that leads nowhere, sees a plain page of the activity ("This page is not available to you", the reason and a
button back), never an error page.

| Capability | Risks | Default archetypes |
|---|---|---|
| `mod/contribution:addinstance` | XSS | editingteacher, manager |
| `mod/contribution:view` | | student, teacher, editingteacher, manager |
| `mod/contribution:rate` | | student |
| `mod/contribution:writestatement` | | student |
| `mod/contribution:viewreports` | personal | teacher, editingteacher, manager |
| `mod/contribution:manageleads` | personal | teacher, editingteacher, manager |
| `mod/contribution:managerounds` | configuration, personal | editingteacher, manager |
| `mod/contribution:viewownresults` | | student |
| `mod/contribution:release` | personal | editingteacher, manager |
| `mod/contribution:exportresults` | personal | teacher, editingteacher, manager |
| `mod/contribution:approveoverride` | personal | editingteacher, manager |
| `mod/contribution:proposeoverride` | personal | teacher, editingteacher, manager |
| `mod/contribution:adjudicate` | personal | editingteacher, manager |
| `mod/contribution:reopenadjudicated` | personal | manager |
| `mod/contribution:requestexcusal` | | student |
| `mod/contribution:manageexcusals` | personal | teacher, editingteacher, manager |
| `mod/contribution:manageoverrides` | personal | editingteacher, manager (on upgrade, every role that holds manageexcusals) |
| `mod/contribution:moderate` | personal, spam | teacher, editingteacher, manager |
| `mod/contribution:appeal` | | student |

The templates of an activity's setup have two more: `mod/contribution:managetemplates` and
`mod/contribution:managesitetemplates`. Entries on a student's behalf from the command line have
`mod/contribution:enteronbehalf` (personal, data loss; no archetype).

## Notices and scheduled tasks

Notices go by popup and e-mail unless a user chooses otherwise, only to people who can open the page they link to, each in
the reader's language and time zone: rounds that open, reminders, new people to rate, results released or changed,
extensions, appeals, proposals; for teachers also new flags, teams held back at a release, a lead who missed a round, and
results that could not be released at the final release date.

Scheduled tasks open and close rounds (every 5 minutes), send reminders and release results at their dates (every 15
minutes), show every grade at the final release date (hourly) and delete old drafts (daily). One damaged activity never
stops the others.

## Privacy

The plugin stores who rates whom, the ratings, comments and statements with their files, the results and every change to
them, requests, overrides of dates, flags, appeals and the entries made on a student's behalf. The privacy provider
describes, exports and deletes all of it.

What an export gives a person mirrors what they may see: how many people rated them, never who; a number as "too few
ratings" where the page says so; a comment a teacher withheld only as that fact, with the teacher's note; a flag only as the
fact that it names them. The full texts stay in the writers' own exports. Whether to give a withheld text to the person
it is about is a question for the site's own data-protection process, which weighs the rights of the raters (GDPR Article
15(4)).

Course reset offers six choices: everything students did in the rounds with what came of it, the statements, the team leads,
the primary teams, and the overrides for students and for teams.

## No warranty, no liability

Contribution 360 is provided as is and where is, without warranty of any kind, express or implied, including any
warranty that it is fit for a particular purpose. The maintainer accepts no liability for any loss or damage
arising from its use, including the loss or alteration of data or grades. Test it on a copy of your own site
before you rely on it. These sentences restate sections 15 and 16 of the GNU GPL, which govern.

## Licence, copyright and names

Copyright 2026 jsp <plugins@resources4moodle.icu>. The plugin is free software under the GNU General
Public License, version 3 or (at your option) any later version (https://www.gnu.org/copyleft/gpl.html):
`LICENSE` holds the full text, and every PHP, JavaScript and template file says so in its header.

`NOTICE` adds three terms that section 7 of the GNU GPL version 3 allows, so that the free plugin stays
free and recognisable whoever copies or changes it:
- keep the copyright notices and the authors' names in every file's header and in this README, in every
  copy and in every modified version;
- mark a modified version as modified, in its README and in the release string of its `version.php`, and
  do not present it as the original or as made by its authors;
- the names "Contribution 360" and "Resources4Moodle" come with no rights: a modified version that anyone
  else distributes must use a different name.

Anyone who distributes the plugin, changed or not, must pass on its source and the same freedoms under the
GNU GPL. Nothing in these terms limits anyone's freedom to use, study, share or change the program. Every
copy and every release must carry `LICENSE` and `NOTICE`.
