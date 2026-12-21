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
 *  - the pair messages ({iassign_group_message}, {iassign}.collab_messages): a message channel per activity and group,
 *    with sentence starters (language strings group_starter_*), also only after the student's first attempt. With the
 *    channel off ("plano B"), the panel links the Moodle group conversation, when it exists.
 *  - message before submitting ({iassign}.collab_require_message, see gate()): when a teammate already has a version,
 *    the student can only submit after sending a message in this activity after that version came to exist - checked
 *    in the browser and in the server (locallib.php!get_answer(), a refused submission is kept as a saved state).
 *
 * A student without a group, or alone in the group, works as in an individual activity (group_collab::group_status()).
 *
 * Used by classes/group_collab.php (save_state()), group_ajax.php (status, peerversionraw, message), locallib.php
 * (get_answer(), the group panel) and group_messages.php (the teacher's view of the messages of all pairs).
 *
 * @package   mod_iassign
 * @copyright iMath (http://www.matematica.br) and LInE (http://line.ime.usp.br) - Computer Science Dep. of IME-USP (Brazil)
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_iassign;

defined('MOODLE_INTERNAL') || die();

class collab_script {

  /** Longest pair message, in characters. */
  const MESSAGE_MAXLENGTH = 1000;
  /** How many messages the panel loads at most (the newest ones). */
  const MESSAGES_LIMIT = 300;
  /** Sentence starters of the pair messages: key (stored in {iassign_group_message}.starter) => language string. */
  const STARTERS = array(
    'explain'       => 'group_starter_explain',
    'notunderstood' => 'group_starter_notunderstood',
    'maybewrong'    => 'group_starter_maybewrong',
    'askwhy'        => 'group_starter_askwhy',
    'agree'         => 'group_starter_agree'
    );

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
  //  After unlocking also the pair messages newer than message id $msgafter ('messages', see message_info()) or, with
  //  the channel off, the link to the Moodle group conversation ('conversationurl', '' = none).
  public function status ($statementid, $userid, $msgafter = 0) {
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

    $channel = $this->messages_enabled();
    return array(
      'gate'            => $this->gate($statementid, $userid),
      'members'         => $this->collab->members_info($statementid, $this->collab->group_member_ids($userid)),
      'groups'          => $this->collab->group_names($userid),
      'unlocked'        => $unlocked,
      'peers'           => $peers,
      'messages'        => ($unlocked && $channel) ? $this->group_messages($statementid, $userid, $msgafter) : array(),
      'conversationurl' => ($unlocked && !$channel) ? $this->group_conversation_url($userid) : ''
      );
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Message before submitting

  /// The message rule applies in this activity: channel on and "Require a message before submitting" on.
  public function message_required () {
    $iassign = $this->collab->iassign();
    return $this->messages_enabled() && (!isset($iassign->collab_require_message) || !empty($iassign->collab_require_message));
    }

  /// Message before submitting: when the rule is on and a teammate already has a version, the student can only submit
  //  after sending at least one message in this activity after the FIRST version of a teammate came to exist (T).
  //  @return array 'required' (rule on and the student has a teammate), 'haspeers', 'peerversiontime' (T, 0 = no
  //          teammate has a version yet), 'peernames' (who has a version), 'satisfied' (a message of the student since T,
  //          or nothing to satisfy), 'blocked' (= required, T > 0 and not satisfied) and 'unlocked' (see is_unlocked())
  public function gate ($statementid, $userid) {
    global $DB;
    $peers = $this->peer_ids($userid);
    $required = $peers && $this->message_required();

    $first = 0;
    $peernames = array();
    if ($peers) {
      $users = group_collab::users_by_id($peers);
      foreach ($peers as $peerid) {
        $time = $this->first_version_time($statementid, $peerid);
        if (!$time)
          continue;
        if (!$first || $time < $first)
          $first = $time;
        if (isset($users[$peerid]))
          $peernames[] = fullname($users[$peerid]);
        }
      }

    $satisfied = true;
    if ($required && $first)
      $satisfied = $DB->record_exists_select('iassign_group_message',
        'iassign_statementid = :statementid AND groupid = :groupid AND userid = :userid AND timecreated >= :since',
        array('statementid' => $statementid, 'groupid' => $this->collab->scripted_groupid($userid), 'userid' => $userid,
              'since' => $first));

    return array(
      'required'        => (bool) $required,
      'haspeers'        => (bool) $peers,
      'peerversiontime' => (int) $first,
      'peernames'       => $peernames,
      'satisfied'       => (bool) $satisfied,
      'blocked'         => ($required && $first && !$satisfied),
      'unlocked'        => $this->is_unlocked($statementid, $userid)
      );
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Pair messages

  /// The pair message channel is on in this activity ({iassign}.collab_messages; on when the field is missing).
  public function messages_enabled () {
    $iassign = $this->collab->iassign();
    return !isset($iassign->collab_messages) || !empty($iassign->collab_messages);
    }

  /// Why the student can not read/send pair messages now: '' = they can; 'disabled' (channel off), 'nogroup' (no
  //  teammate) or 'locked' (before the first attempt - the messages open together with the teammates' versions).
  public function messages_closed_reason ($statementid, $userid) {
    if (!$this->messages_enabled())
      return 'disabled';
    if (!$this->peer_ids($userid))
      return 'nogroup';
    if (!$this->is_unlocked($statementid, $userid))
      return 'locked';
    return '';
    }

  /// The sentence starters: key => text of the button (language string; "…" marks where the student goes on writing).
  public static function starters () {
    $starters = array();
    foreach (self::STARTERS as $key => $string)
      $starters[$key] = get_string($string, 'iassign');
    return $starters;
    }

  /// The part of a starter before its "…" (or "...") - what must still be in a message for the starter to count as used.
  public static function starter_prefix ($text) {
    foreach (array('…', '...') as $mark) {
      $pos = \core_text::strpos($text, $mark);
      if ($pos !== false)
        return trim(\core_text::substr($text, 0, $pos));
      }
    return trim($text);
    }

  /// Stores a message of the student ($userid = the current user) to their group in this activity.
  //  $text: as typed (plain text, stored as is - never HTML; see message_info() for the output).
  //  $starter: key of the sentence starter the student used (the first one clicked whose text is still in the message),
  //  '' = none; kept only when it is a known starter and its text really is in the message.
  //  @return array reply for group_ajax.php: status 'OK' with 'message' (see message_info()), or 'ERROR' with 'error' =
  //          'disabled', 'nogroup', 'locked', 'empty' or 'toolong'
  public function post_message ($statementid, $userid, $text, $starter = '') {
    global $DB;

    $reason = $this->messages_closed_reason($statementid, $userid);
    if ($reason)
      return array('status' => 'ERROR', 'error' => $reason);

    $text = str_replace(array("\r\n", "\r"), "\n", (string) $text);
    $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text); // control characters (keeps tab and new line)
    if ($clean !== null)
      $text = $clean;
    $text = trim($text);
    if ($text === '')
      return array('status' => 'ERROR', 'error' => 'empty');
    if (\core_text::strlen($text) > self::MESSAGE_MAXLENGTH)
      return array('status' => 'ERROR', 'error' => 'toolong');

    $starters = self::starters();
    $starter = (string) $starter;
    if (!isset($starters[$starter]) || \core_text::strpos(\core_text::strtolower($text),
          \core_text::strtolower(self::starter_prefix($starters[$starter]))) === false)
      $starter = '';

    $message = (object) array(
      'iassign_statementid' => (int) $statementid,
      'groupid'             => $this->collab->scripted_groupid($userid),
      'userid'              => (int) $userid,
      'message'             => $text,
      'starter'             => $starter,
      'timecreated'         => time()
      );
    $message->id = $DB->insert_record('iassign_group_message', $message);

    $this->collab->trigger_event('group_message_sent', $statementid, $message->id, array(
      'starter' => $starter,
      'length'  => \core_text::strlen($text),
      'groupid' => (int) $message->groupid));

    $names = array();
    foreach (group_collab::users_by_id(array($userid)) as $user)
      $names[$user->id] = fullname($user);
    return array('status' => 'OK', 'message' => $this->message_info($message, $names));
    }

  /// The pair messages of the student's group in this activity with id > $afterid (oldest first, at most the newest
  //  MESSAGES_LIMIT) - empty when the student can not read them (see messages_closed_reason()).
  public function messages ($statementid, $userid, $afterid = 0) {
    if ($this->messages_closed_reason($statementid, $userid))
      return array();
    return $this->group_messages($statementid, $userid, $afterid);
    }

  /// messages() without the checks (the caller already did them).
  protected function group_messages ($statementid, $userid, $afterid) {
    $groupid = $this->collab->scripted_groupid($userid);
    if (!$groupid)
      return array();
    return $this->messages_info(self::message_rows($statementid, $groupid, $afterid, self::MESSAGES_LIMIT));
    }

  /// {iassign_group_message} rows of one activity (and one group, $groupid > 0) with id > $afterid, oldest first;
  //  $limit > 0: only the newest $limit.
  public static function message_rows ($statementid, $groupid = 0, $afterid = 0, $limit = 0) {
    global $DB;
    $where = 'iassign_statementid = :statementid AND id > :afterid';
    $params = array('statementid' => $statementid, 'afterid' => (int) $afterid);
    if ($groupid) {
      $where .= ' AND groupid = :groupid';
      $params['groupid'] = $groupid;
      }
    $rows = $DB->get_records_select('iassign_group_message', $where, $params, 'id DESC', '*', 0, max(0, (int) $limit));
    return array_reverse(array_values($rows));
    }

  /// message_info() of several rows (author names resolved at once).
  public function messages_info ($rows) {
    $userids = array();
    foreach ($rows as $row)
      $userids[$row->userid] = (int) $row->userid;
    $names = array();
    foreach (group_collab::users_by_id(array_values($userids)) as $user)
      $names[$user->id] = fullname($user);
    $list = array();
    foreach ($rows as $row)
      $list[] = $this->message_info($row, $names);
    return $list;
    }

  /// One message for the panel: 'html' is the text escaped by Moodle (format_text() of plain text, no filters); the
  //  author's name is plain text (the panel inserts it as text).
  protected function message_info ($message, $names) {
    global $USER;
    return array(
      'id'      => (int) $message->id,
      'userid'  => (int) $message->userid,
      'author'  => isset($names[$message->userid]) ? $names[$message->userid] : '',
      'mine'    => ($message->userid == $USER->id),
      'html'    => self::format_message($message->message, \context_module::instance($this->collab->cm()->id)),
      'starter' => (string) $message->starter,
      'time'    => (int) $message->timecreated,
      'timestr' => group_collab::time_str($message->timecreated)
      );
    }

  /// The text of a message as safe HTML: plain text escaped by Moodle, line breaks kept, no filters/links.
  public static function format_message ($text, $context) {
    return format_text($text, FORMAT_PLAIN, array('filter' => false, 'para' => false, 'context' => $context));
    }

  /// Channel off ("plano B"): link to the Moodle conversation of the student's group, '' when there is none (messaging
  //  disabled in the site, or group messaging not enabled for the group).
  public function group_conversation_url ($userid) {
    global $CFG;
    $groupid = $this->collab->scripted_groupid($userid);
    if (!$groupid || empty($CFG->messaging) || !class_exists('\\core_message\\api') ||
        !method_exists('\\core_message\\api', 'get_conversation_by_area'))
      return '';
    $conversation = \core_message\api::get_conversation_by_area('core_group', 'groups', $groupid,
      \context_course::instance($this->collab->courseid())->id);
    if (!$conversation || empty($conversation->enabled))
      return '';
    return (new \moodle_url('/message/index.php', array('convid' => $conversation->id)))->out(false);
    }

  } // class collab_script
