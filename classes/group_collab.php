<?php
/**
 * Group collaboration support for iAssign activities: group members, presence, saved states ("Save current state"),
 * conflict detection, version history and restore.
 *
 * Used by:
 *  - locallib.php (class iassign): save_state(), group submission sync, the group panel printed above the iLM
 *  - group_ajax.php: lightweight AJAX endpoint polled by the group panel (status, history, version, restore)
 *  - classes/collab_script.php: scripted collaboration (teammates' versions, pair messages, message before submitting)
 *
 * Group modes of an iAssign instance (see mode()):
 *  - MODE_INDIVIDUAL: no group work;
 *  - MODE_SHARED ({iassign}.group_submission = 1): one submission shared by the group - saved states and submissions are
 *    replicated to every member;
 *  - MODE_SCRIPT ({iassign}.collab_script = 1): scripted collaboration - each member has their own solution and grade
 *    (nothing is replicated), see classes/collab_script.php.
 * group_member_ids() = the student's group (both group modes); member_ids() = who shares the student's submission
 * (the group only in MODE_SHARED). The group size logged for the research always comes from group_member_ids().
 *
 * Saved states live in {iassign_submission_state}, an append-only log: in a shared-submission activity every save inserts
 * one identical row per group member ('userid'), with 'authorid' = who actually clicked "Save". Restoring an old version
 * never deletes anything: it appends a new state with the old content.
 *
 * @package   mod_iassign
 * @copyright iMath (http://www.matematica.br) and LInE (http://line.ime.usp.br) - Computer Science Dep. of IME-USP (Brazil)
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_iassign;

defined('MOODLE_INTERNAL') || die();

class group_collab {

  /** Group mode: individual activity (no group work). */
  const MODE_INDIVIDUAL = 0;
  /** Group mode: one submission shared by the group ({iassign}.group_submission = 1). */
  const MODE_SHARED = 1;
  /** Group mode: scripted collaboration ({iassign}.collab_script = 1). */
  const MODE_SCRIPT = 2;

  /** Polling interval of the group panel while some teammate has the activity open (ms). */
  const POLL_FAST_MS = 3000;
  /** Polling interval of the group panel while the student is alone in the activity (ms). */
  const POLL_SLOW_MS = 10000;
  /** A member is "online" while their last heartbeat is at most this old (> 2 slow polls). */
  const ONLINE_SECONDS = 25;
  /** Moodle user preference with the student's "Sync automatically" choice (1 = on, the default; 0 = off). */
  const AUTOSYNC_PREF = 'iassign_group_autosync';
  /** How many versions the history lists. */
  const HISTORY_LIMIT = 50;
  /** Research heartbeat of the activity page (both conditions), see heartbeat_session() (ms). */
  const HEARTBEAT_MS = 15000;
  /** A work session ends when no heartbeat arrives for this long (4 missed heartbeats). */
  const SESSION_GAP_SECONDS = 60;

  /** @var \stdClass {iassign} record */
  protected $iassign;
  /** @var \stdClass|\cm_info course module */
  protected $cm;
  /** @var int course id */
  protected $courseid;
  /** @var collab_script|null scripted collaboration helper, see script() */
  protected $script = null;

  public function __construct ($iassign, $cm, $courseid) {
    $this->iassign = $iassign;
    $this->cm = $cm;
    $this->courseid = $courseid;
    }

  /// Triggers one of the research events (classes/event/*) of the current user in this iAssign instance.
  //  'other' always gets iassign_statementid, groupsize (1 = individual condition) and groupmode (MODE_*).
  //  $data: extra event data, e.g. array('relateduserid' => ...).
  public function trigger_event ($eventname, $statementid, $objectid, $other = array(), $data = array()) {
    global $USER;
    $other['iassign_statementid'] = (int) $statementid;
    $other['groupsize'] = $this->group_size($USER->id);
    $other['groupmode'] = $this->mode();
    $class = '\\mod_iassign\\event\\' . $eventname;
    $event = $class::create(array_merge($data, array(
      'objectid' => (int) $objectid,
      'context'  => \context_module::instance($this->cm->id),
      'other'    => $other
      )));
    $event->trigger();
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Group mode and membership

  /// Group mode (MODE_*) of an {iassign} record (or of the settings form values).
  public static function mode_of ($iassign) {
    if (!empty($iassign->collab_script))
      return self::MODE_SCRIPT;
    if (!empty($iassign->group_submission))
      return self::MODE_SHARED;
    return self::MODE_INDIVIDUAL;
    }

  /// Group mode (MODE_*) of this iAssign instance.
  public function mode () {
    return self::mode_of($this->iassign);
    }

  /// The {iassign} record of this instance.
  public function iassign () {
    return $this->iassign;
    }

  /// The course module of this instance.
  public function cm () {
    return $this->cm;
    }

  /// Id of the course of this instance.
  public function courseid () {
    return $this->courseid;
    }

  /// Ids of the groups of $userid that count for this iAssign instance
  //  (empty in an individual activity, or when the student has no group).
  //  Scripted collaboration: a single group, the pair - the lowest id if the student is in several groups of the grouping.
  public function user_groupids ($userid) {
    $mode = $this->mode();
    if ($mode == self::MODE_INDIVIDUAL)
      return array();

    $groupingid = (isset($this->cm->groupingid) && $this->cm->groupingid) ? $this->cm->groupingid : 0;
    $usergroups = groups_get_user_groups($this->courseid, $userid);
    if ($groupingid) // activity restricted to a grouping: only groups of that grouping count
      $groupids = !empty($usergroups[$groupingid]) ? $usergroups[$groupingid] : array();
    else
      $groupids = isset($usergroups[0]) ? $usergroups[0] : array();

    if ($mode == self::MODE_SCRIPT && count($groupids) > 1) {
      $groupids = array_map('intval', array_values($groupids));
      sort($groupids, SORT_NUMERIC);
      return array($groupids[0]);
      }
    return $groupids;
    }

  /// Scripted collaboration: id of the student's group (pair) in this activity, 0 = no group.
  public function scripted_groupid ($userid) {
    if ($this->mode() != self::MODE_SCRIPT)
      return 0;
    $groupids = $this->user_groupids($userid);
    return $groupids ? (int) reset($groupids) : 0;
    }

  /// Userids of the student's group in this activity, the student included (array($userid) alone when the activity is
  //  individual or the student has no group). Both group modes.
  public function group_member_ids ($userid) {
    $groupids = $this->user_groupids($userid);
    if (empty($groupids))
      return array($userid);

    $members = array();
    foreach ($groupids as $groupid)
      foreach (groups_get_members($groupid, 'u.id') as $member)
        $members[$member->id] = (int) $member->id;

    if (empty($members))
      return array($userid);
    return array_values($members);
    }

  /// Group size logged for the research (1 = individual condition, or a student without group / alone in the group).
  public function group_size ($userid) {
    return count($this->group_member_ids($userid));
    }

  /// Userids that must share the same submission as $userid: the group in a shared-submission activity; otherwise
  //  (individual activity, scripted collaboration) array($userid) alone - so nothing is replicated.
  public function member_ids ($userid) {
    if ($this->mode() != self::MODE_SHARED)
      return array($userid);
    return $this->group_member_ids($userid);
    }

  /// Names of the groups of $userid that count for this iAssign instance.
  public function group_names ($userid) {
    $names = array();
    foreach ($this->user_groupids($userid) as $groupid)
      $names[] = format_string(groups_get_group_name($groupid));
    return $names;
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Saved states

  /// Most recent saved state of $userid in the activity (without the content), or false.
  public function latest_state ($statementid, $userid) {
    global $DB;
    $rows = $DB->get_records('iassign_submission_state',
      array('iassign_statementid' => $statementid, 'userid' => $userid),
      'timecreated DESC, id DESC', 'id, timecreated, authorid', 0, 1);
    return $rows ? reset($rows) : false;
    }

  /// Public info (who/when) of a saved state - never the content.
  public function state_info ($state) {
    global $USER;
    $authorid = (int) $state->authorid;
    $authorname = '';
    if ($authorid) {
      $users = self::users_by_id(array($authorid));
      if ($users)
        $authorname = fullname(reset($users));
      }
    return array(
      'id'         => isset($state->id) ? (int) $state->id : 0,
      'time'       => (int) $state->timecreated,
      'timestr'    => self::time_str($state->timecreated),
      'authorid'   => $authorid,
      'authorname' => $authorname,
      'mine'       => ($authorid == $USER->id)
      );
    }

  /// Stores a new state ("Save current state") for $userid and, in a shared-submission activity, for every teammate.
  //  @param int $base_time timecreated of the state the student's page is working over (-1: do not check)
  //  @param bool $force true: save even if a teammate saved a newer state after $base_time
  //  @param int $hascontent 1 = the content differs from what the iLM returned right after loading (computed by the
  //         scripted collaboration panel, see collab_script); 1 when unknown and in the other modes. Forced to 1 once
  //         the student has a version with content (collab_script::effective_hascontent())
  //  @return array reply for the AJAX caller: status 'OK' (with 'time', 'latest'), 'CONFLICT' (with 'latest') or 'ERROR';
  //          scripted collaboration also gets 'unlocked' and 'hascontent' (see collab_script::after_attempt())
  public function save_state ($statementid, $userid, $content, $base_time = -1, $force = false, $hascontent = 1) {
    global $USER;

    $members = $this->member_ids($userid);
    $forced = false; // saved over a newer teammate state the student knew about (after a conflict warning / "Keep mine")
    $hascontent = $hascontent ? 1 : 0;

    // Group activity: refuse to silently overwrite a state saved by a teammate after the student's page was loaded
    if (count($members) > 1 && $base_time >= 0) {
      $latest = $this->latest_state($statementid, $userid);
      if ($latest && $latest->timecreated > $base_time && $latest->authorid != $USER->id) {
        if (!$force) {
          $this->trigger_event('save_conflict', $statementid, $statementid, array('otherauthorid' => (int) $latest->authorid));
          return array('status' => 'CONFLICT', 'latest' => $this->state_info($latest));
          }
        $forced = true;
        }
      }

    // Scripted collaboration: the first attempt with content unlocks the teammates' versions, and after it every save
    // counts as with content (see collab_script). Other modes: always with content.
    $script = ($this->mode() == self::MODE_SCRIPT) ? $this->script() : null;
    $wasunlocked = $script ? $script->is_unlocked($statementid, $userid) : true;
    $hascontent = collab_script::effective_hascontent($hascontent, $wasunlocked);

    $reply = $this->store_state($statementid, $userid, $content, $hascontent);
    if ($reply['status'] == 'OK') {
      $other = array('forced' => $forced ? 1 : 0);
      if ($script)
        $other['hascontent'] = $hascontent;
      $this->trigger_event('state_saved', $statementid, $reply['latest']['id'], $other);
      if ($script)
        $reply = $script->after_attempt($statementid, $userid, 'save', $hascontent, $wasunlocked, $reply);
      }
    return $reply;
    }

  /// Appends $content as the newest state of $userid and, in a shared-submission activity, of every teammate
  //  (authorid = current user). $hascontent: see save_state().
  public function store_state ($statementid, $userid, $content, $hascontent = 1) {
    global $DB, $USER;

    $members = $this->member_ids($userid);
    $timenow = time();
    $myid = 0;
    foreach ($members as $memberid) {
      $newentry = new \stdClass();
      $newentry->iassign_statementid = $statementid;
      $newentry->userid = $memberid;
      $newentry->timecreated = $timenow;
      $newentry->answer = $content;
      $newentry->authorid = $USER->id; // who actually saved (the row is replicated to every member)
      $newentry->hascontent = $hascontent ? 1 : 0;
      $id = $DB->insert_record('iassign_submission_state', $newentry);
      if (!$id)
        return array('status' => 'ERROR', 'error' => 'insert');
      if ($memberid == $userid)
        $myid = $id;
      }

    $saved = (object) array('id' => $myid, 'timecreated' => $timenow, 'authorid' => $USER->id);
    return array('status' => 'OK', 'time' => $timenow, 'latest' => $this->state_info($saved));
    }

  /// SQL condition (and params) of the saved states of $userid that belong to their version history. Scripted
  //  collaboration: only the student's own versions ("Restore" never brings back a teammate's work); authorid = 0 are
  //  legacy rows (before 3.0.16).
  protected function history_where ($statementid, $userid) {
    $where = 'iassign_statementid = :statementid AND userid = :userid';
    $params = array('statementid' => $statementid, 'userid' => $userid);
    if ($this->mode() == self::MODE_SCRIPT) {
      $where .= ' AND (authorid = :authorid OR authorid = 0)';
      $params['authorid'] = $userid;
      }
    return array($where, $params);
    }

  /// Version history of $userid in the activity (newest first, without contents), one page: $limit versions from $offset.
  public function history ($statementid, $userid, $offset = 0, $limit = self::HISTORY_LIMIT) {
    global $DB;
    list($where, $params) = $this->history_where($statementid, $userid);
    $rows = $DB->get_records_select('iassign_submission_state', $where, $params,
      'timecreated DESC, id DESC', 'id, timecreated, authorid, hascontent', max(0, (int) $offset), max(1, (int) $limit));

    // Resolve all author names at once
    $authorids = array();
    foreach ($rows as $row)
      if ($row->authorid)
        $authorids[$row->authorid] = $row->authorid;
    $authors = self::users_by_id(array_values($authorids));

    global $USER;
    $versions = array();
    foreach ($rows as $row) {
      $versions[] = array(
        'id'         => (int) $row->id,
        'time'       => (int) $row->timecreated,
        'timestr'    => self::time_str($row->timecreated),
        'authorname' => isset($authors[$row->authorid]) ? fullname($authors[$row->authorid]) : '',
        'mine'       => ($row->authorid == $USER->id),
        'hascontent' => (int) $row->hascontent
        );
      }
    return $versions;
    }

  /// One saved state of $userid (with content), or false when it does not exist / is not in their history.
  public function get_version ($statementid, $userid, $stateid) {
    global $DB;
    list($where, $params) = $this->history_where($statementid, $userid);
    $params['stateid'] = $stateid;
    return $DB->get_record_select('iassign_submission_state', $where . ' AND id = :stateid', $params);
    }

  /// Restores an old version: appends it as a new state (for the whole group), so nothing is lost and it can be undone.
  //  $direction: 'back' = a version older than the one the student had loaded ("Restore"),
  //              'forward' = a newer one ("Update") - only recorded in the event, for the research log.
  public function restore ($statementid, $userid, $stateid, $direction = 'back') {
    $version = $this->get_version($statementid, $userid, $stateid);
    if (!$version)
      return array('status' => 'ERROR', 'error' => 'version');
    // Same "with content" flag as the restored version - forced to 1 once the student has a version with content
    $wasunlocked = ($this->mode() != self::MODE_SCRIPT) || $this->script()->is_unlocked($statementid, $userid);
    $hascontent = collab_script::effective_hascontent(isset($version->hascontent) ? $version->hascontent : 1, $wasunlocked);
    $reply = $this->store_state($statementid, $userid, $version->answer, $hascontent);
    if ($reply['status'] == 'OK')
      $this->trigger_event('version_restored', $statementid, $reply['latest']['id'],
        array('fromstateid' => (int) $stateid, 'direction' => $direction == 'forward' ? 'forward' : 'back'));
    return $reply;
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Research instrumentation (identical in individual and group conditions)

  /// Work sessions: called on every heartbeat of the activity page (open and visible, see iassign::iassign_activity_tracker()).
  //  Extends the current session of $userid while heartbeats keep coming (gap <= SESSION_GAP_SECONDS), otherwise starts a
  //  new one. $active: the student used keyboard/mouse since the previous heartbeat -> counts as active time.
  public function heartbeat_session ($statementid, $userid, $active) {
    global $DB;
    $timenow = time();

    $last = $DB->get_records('iassign_session', array('iassign_statementid' => $statementid, 'userid' => $userid),
      'timeend DESC, id DESC', '*', 0, 1);
    $last = $last ? reset($last) : false;

    if ($last && $last->timeend >= $timenow - self::SESSION_GAP_SECONDS) {
      if ($active) // at most one (generous) heartbeat interval per heartbeat: never counts long pauses
        $last->activeseconds += min($timenow - $last->timeend, 2 * (int) (self::HEARTBEAT_MS / 1000));
      $last->timeend = $timenow;
      $DB->update_record('iassign_session', $last);
      return $last->id;
      }

    return $DB->insert_record('iassign_session', (object) array(
      'iassign_statementid' => $statementid,
      'userid'              => $userid,
      'groupsize'           => $this->group_size($userid), // also the pair in scripted collaboration (not only shared submissions)
      'timestart'           => $timenow,
      'timeend'             => $timenow,
      'activeseconds'       => 0
      ));
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Presence / panel data

  /// Registers that $userid has the activity open right now.
  public function heartbeat ($statementid, $userid) {
    global $DB;
    $timenow = time();
    $presence = $DB->get_record('iassign_group_presence', array('iassign_statementid' => $statementid, 'userid' => $userid));
    if ($presence) {
      $presence->timemodified = $timenow;
      $DB->update_record('iassign_group_presence', $presence);
      }
    else {
      try {
        $DB->insert_record('iassign_group_presence',
          (object) array('iassign_statementid' => $statementid, 'userid' => $userid, 'timemodified' => $timenow));
        }
      catch (\dml_exception $e) { } // concurrent first heartbeat (unique index): the other request already registered it
      }
    }

  /// Members $memberids with their presence ("online" = the activity is open now), ordered by name.
  public function members_info ($statementid, $memberids) {
    global $DB, $USER;

    $timenow = time();
    $presence = array();
    if ($memberids) {
      list($insql, $params) = $DB->get_in_or_equal($memberids, SQL_PARAMS_NAMED);
      $params['statementid'] = $statementid;
      $presence = $DB->get_records_select_menu('iassign_group_presence',
        "iassign_statementid = :statementid AND userid $insql", $params, '', 'userid, timemodified');
      }

    $members = array();
    foreach (self::users_by_id($memberids) as $user) {
      $online = ($user->id == $USER->id) ||
        (isset($presence[$user->id]) && $presence[$user->id] >= $timenow - self::ONLINE_SECONDS);
      $members[] = array(
        'id'       => (int) $user->id,
        'name'     => fullname($user),
        'initials' => \core_text::strtoupper(\core_text::substr($user->firstname, 0, 1) . \core_text::substr($user->lastname, 0, 1)),
        'me'       => ($user->id == $USER->id),
        'online'   => $online
        );
      }
    return $members;
    }

  /// Situation of $userid in a group activity, recorded for the research (event 'activity_opened'):
  //  'individual' (individual activity), 'nogroup' (no group in the activity's grouping), 'alone' (only member of the
  //  group) or 'group'. 'nogroup' and 'alone' work as an individual activity.
  public function group_status ($userid) {
    if ($this->mode() == self::MODE_INDIVIDUAL)
      return 'individual';
    if (!$this->user_groupids($userid))
      return 'nogroup';
    return $this->group_size($userid) > 1 ? 'group' : 'alone';
    }

  /// Scripted collaboration helper (classes/collab_script.php) of this instance.
  public function script () {
    if ($this->script === null)
      $this->script = new collab_script($this);
    return $this->script;
    }

  /// Data shown by the group panel: members (with "online"), groups, the latest saved state and the last submission.
  public function status_data ($statementid, $userid) {
    global $DB;

    $members = $this->members_info($statementid, $this->member_ids($userid));

    $latest = $this->latest_state($statementid, $userid);

    $submission = $DB->get_record('iassign_submission',
      array('iassign_statementid' => $statementid, 'userid' => $userid), 'id, timemodified, status');
    $submission_info = null;
    if ($submission && $submission->status > 0)
      $submission_info = array('time' => (int) $submission->timemodified, 'timestr' => self::time_str($submission->timemodified));

    return array(
      'members'    => $members,
      'groups'     => $this->group_names($userid),
      'latest'     => $latest ? $this->state_info($latest) : null,
      'submission' => $submission_info
      );
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Helpers

  /// {user} records (with the fields fullname() needs) for the given ids, indexed by id, ordered by name.
  public static function users_by_id ($userids) {
    global $DB;
    if (empty($userids))
      return array();
    $fields = 'id, ' . implode(', ', \core_user\fields::get_name_fields());
    return $DB->get_records_list('user', 'id', $userids, 'firstname, lastname', $fields);
    }

  public static function time_str ($time) {
    return userdate($time, get_string('strftimedatetimeshort', 'langconfig'));
    }

  } // class group_collab
