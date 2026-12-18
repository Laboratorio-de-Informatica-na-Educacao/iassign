<?php
/**
 * Scripted collaboration ("Colaboração com roteiro", {iassign}.collab_script = 1): a group mode in which each member of
 * the group (pair) saves and submits their own solution and gets their own grade - nothing is replicated (see
 * group_collab::member_ids()) - while the group panel (locallib.php!iassign_group_panel()) offers:
 *  - the newest version of each teammate (their newest saved state with content or their submission with content,
 *    whichever is newer), read only, beside the student's own screen - but only after the student's first attempt
 *    (see is_unlocked()).
 *
 * "With content" = the answer differs from the one the iLM returned right after loading (the baseline); the panel
 * measures it in the browser (see locallib.php!iassign_group_panel_js(), G.hasContent()). Stored in
 * {iassign_submission_state}.hascontent for saved states and in {iassign_submission}.contenttime (date of the first
 * submission with content) for submissions - the submission row is overwritten on every submission. Once the student has
 * a version with content, every later save/submission counts as with content (effective_hascontent()).
 *
 * A student without a group, or alone in the group, works as in an individual activity (group_collab::group_status()).
 *
 * Used by classes/group_collab.php (save_state()), group_ajax.php (status, peerversionraw) and locallib.php (get_answer(),
 * the group panel).
 *
 * @package   mod_iassign
 * @copyright iMath (http://www.matematica.br) and LInE (http://line.ime.usp.br) - Computer Science Dep. of IME-USP (Brazil)
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_iassign;

defined('MOODLE_INTERNAL') || die();

class collab_script {

  /** @var group_collab group helper of the iAssign instance */
  protected $collab;

  public function __construct (group_collab $collab) {
    $this->collab = $collab;
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Group

  /// Ids of the other members of the student's group (pair or trio) in this activity; empty = works as individual.
  public function peer_ids ($userid) {
    if (!$this->collab->scripted_groupid($userid))
      return array();
    return array_values(array_diff($this->collab->group_member_ids($userid), array((int) $userid)));
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Versions

  /// SQL condition of the saved states written by the student (:userid = :authorid) that count as a version: with content.
  //  authorid = 0: legacy rows (before 3.0.16).
  protected static function content_states_where () {
    return 'iassign_statementid = :statementid AND userid = :userid AND (authorid = :authorid OR authorid = 0) AND hascontent = 1';
    }

  /// The submission of $userid, if it counts as a version: submitted (status > 0) and with content (contenttime > 0).
  //  Once contenttime is set, every later submission counts as with content (effective_hascontent()), so the current
  //  answer of the row is a version too.
  protected static function content_submission ($statementid, $userid) {
    global $DB;
    $submission = $DB->get_record('iassign_submission', array('iassign_statementid' => $statementid, 'userid' => $userid),
      'id, timemodified, status, contenttime');
    return ($submission && $submission->status > 0 && $submission->contenttime > 0) ? $submission : false;
    }

  /// Newest version of $userid: their newest saved state with content or their submission with content, whichever is newer.
  //  @return \stdClass|false {source: 'state'|'submission', id, time} - without the content
  public function latest_version ($statementid, $userid) {
    global $DB;
    $states = $DB->get_records_select('iassign_submission_state', self::content_states_where(),
      array('statementid' => $statementid, 'userid' => $userid, 'authorid' => $userid),
      'timecreated DESC, id DESC', 'id, timecreated', 0, 1);
    $state = $states ? reset($states) : false;
    $submission = self::content_submission($statementid, $userid);

    $version = false;
    if ($state)
      $version = (object) array('source' => 'state', 'id' => (int) $state->id, 'time' => (int) $state->timecreated);
    if ($submission && (!$version || $submission->timemodified >= $version->time))
      $version = (object) array('source' => 'submission', 'id' => (int) $submission->id, 'time' => (int) $submission->timemodified);
    return $version;
    }

  /// Moment the first version of $userid came to exist (first saved state with content, or first submission with
  //  content); 0 = none.
  public function first_version_time ($statementid, $userid) {
    global $DB;
    $times = array();
    $first = $DB->get_field_select('iassign_submission_state', 'MIN(timecreated)', self::content_states_where(),
      array('statementid' => $statementid, 'userid' => $userid, 'authorid' => $userid));
    if ($first)
      $times[] = (int) $first;
    $submission = self::content_submission($statementid, $userid);
    if ($submission)
      $times[] = (int) $submission->contenttime;
    return $times ? min($times) : 0;
    }

  /// The student already made their first attempt - saved or submitted a version with content: from then on the panel
  //  shows the teammates' versions and the pair messages.
  public function is_unlocked ($statementid, $userid) {
    return $this->first_version_time($statementid, $userid) > 0;
    }

  /// "With content" flag stored for a save/submission: what the browser measured ($posted), except that once the student
  //  has a version with content ($wasunlocked) every later save/submission counts as with content - reopening the
  //  activity resets the browser baseline to the restored version, so an unchanged resubmission must not look empty.
  public static function effective_hascontent ($posted, $wasunlocked) {
    return ($posted || $wasunlocked) ? 1 : 0;
    }

  /// Who/when/source of a version, for the panel - never the content.
  public static function version_info ($version) {
    return array(
      'source'  => $version->source,
      'time'    => (int) $version->time,
      'timestr' => group_collab::time_str($version->time)
      );
    }

  /// Newest version of teammate $peerid with its content, for the read-only view (group_ajax.php?action=peerversionraw).
  //  Only for a member of the student's group, and only after the student's first attempt.
  //  @return \stdClass|false see latest_version(), plus 'content'
  public function peer_version ($statementid, $userid, $peerid) {
    global $DB;
    if (!in_array((int) $peerid, $this->peer_ids($userid), true) || !$this->is_unlocked($statementid, $userid))
      return false;
    $version = $this->latest_version($statementid, $peerid);
    if (!$version)
      return false;
    $table = ($version->source == 'state') ? 'iassign_submission_state' : 'iassign_submission';
    $version->content = $DB->get_field($table, 'answer', array('id' => $version->id));
    return ($version->content === false) ? false : $version;
    }

  /// After an attempt of the student - a save ('save'), a submission ('submit') or a submission refused by the message rule
  //  and kept as a saved state ('blockedsubmit'): logs an attempt without content and the moment the first attempt
  //  unlocks the teammates' versions ($wasunlocked: before the attempt; $hascontent: see effective_hascontent()).
  //  @return array $reply plus 'unlocked' and 'hascontent' (used by group_collab::save_state())
  public function after_attempt ($statementid, $userid, $kind, $hascontent, $wasunlocked, $reply = array()) {
    if (!$hascontent)
      $this->collab->trigger_event('attempt_without_content', $statementid, $statementid, array('kind' => $kind));

    $unlocked = $wasunlocked || $this->is_unlocked($statementid, $userid);
    $peers = $this->peer_ids($userid);
    if (!$wasunlocked && $unlocked && $peers) {
      $withversion = 0;
      foreach ($peers as $peerid)
        if ($this->latest_version($statementid, $peerid))
          $withversion++;
      $this->collab->trigger_event('peer_version_unlocked', $statementid, $statementid,
        array('trigger' => $kind, 'peerswithversion' => $withversion));
      }

    $reply['unlocked'] = $unlocked;
    $reply['hascontent'] = $hascontent ? 1 : 0;
    return $reply;
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Group panel

  /// Data of the group panel (first render and group_ajax.php?action=status): members with presence, whether the
  //  student is unlocked, and each teammate - 'hasversion' always, the version (who/when/source) only after unlocking.
  public function status ($statementid, $userid) {
    $unlocked = $this->is_unlocked($statementid, $userid);
    $peers = array();
    foreach (group_collab::users_by_id($this->peer_ids($userid)) as $peer) {
      $version = $this->latest_version($statementid, $peer->id);
      $peers[] = array(
        'id'         => (int) $peer->id,
        'name'       => fullname($peer),
        'hasversion' => (bool) $version,
        'version'    => ($unlocked && $version) ? self::version_info($version) : null
        );
      }

    return array(
      'members'  => $this->collab->members_info($statementid, $this->collab->group_member_ids($userid)),
      'groups'   => $this->collab->group_names($userid),
      'unlocked' => $unlocked,
      'peers'    => $peers
      );
    }

  } // class collab_script
