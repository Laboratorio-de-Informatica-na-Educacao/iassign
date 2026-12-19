<?php
/**
 * Lightweight AJAX endpoint of the group collaboration panel (see locallib.php!iassign::iassign_group_panel()).
 *
 * Unlike view.php it does not render the activity, trigger "viewed" events or update completion, and it releases the
 * session lock right away, so the panel can poll it every few seconds.
 *
 * Parameters: cmid, statementid, sesskey, action =
 *   status  - heartbeat (presence) + group status (members/online, latest saved state, last submission); scripted
 *             collaboration: members/online, whether the student is unlocked and each teammate's newest version
 *             (who/when/source - only after the student's first attempt) and the pair messages with id > 'msgafter'
 *             (also only after the first attempt), see collab_script::status()
 *   history - one page of saved versions (newest first, without contents): 'offset', 'limit' (default 5); replies 'more'
 *   version - content of one saved version ('stateid'), used by the panel to check it can be reopened before restoring
 *   versionraw - content of one saved version as plain text, loaded by the iLM in the history preview ("eye" icon)
 *   peerversionraw - scripted collaboration: newest version of teammate 'peerid' as plain text, loaded by the iLM in the
 *             read-only view - only for a member of the student's group and after the student's first attempt
 *             (logs 'peer_version_opened')
 *   message - scripted collaboration (POST): sends message 'text' (plain text, at most collab_script::MESSAGE_MAXLENGTH
 *             characters) to the student's group; 'starter' = key of the sentence starter used ('' = none). Only with the
 *             channel on, for a member of a group and after the student's first attempt (logs 'group_message_sent')
 *   gate    - scripted collaboration: may the student submit now (message before submitting, collab_script::gate())?
 *             'attempt' = 1: the student clicked "Submit" - a refusal is logged ('submission_blocked', source 'client')
 *   restore - appends version 'stateid' as the newest state of the whole group ('direction' = back/forward, for the log)
 *   heartbeat - research: extends/starts the student's work session ('active' = 1 if keyboard/mouse was used)
 *   autosync  - research: logs the student's "Sync automatically" choice ('enabled', 'initial')
 * Replies JSON: {status: 'OK'|'CONFLICT'|'ERROR', ...}
 *
 * @package   mod_iassign
 * @copyright iMath (http://www.matematica.br) and LInE (http://line.ime.usp.br) - Computer Science Dep. of IME-USP (Brazil)
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../config.php');

$cmid        = required_param('cmid', PARAM_INT);
$statementid = required_param('statementid', PARAM_INT);
$action      = required_param('action', PARAM_ALPHA);

$cm = get_coursemodule_from_id('iassign', $cmid, 0, false, MUST_EXIST);
$course = get_course($cm->course);
require_login($course, false, $cm, false, true);
require_sesskey();

$context = context_module::instance($cm->id);
require_capability('mod/iassign:submitiassign', $context);

// Nothing below writes to the session: release its lock so the frequent polling never blocks the student's other requests
\core\session\manager::write_close();

$iassign = $DB->get_record('iassign', array('id' => $cm->instance), '*', MUST_EXIST);
$statement = $DB->get_record('iassign_statement', array('id' => $statementid, 'iassignid' => $iassign->id), 'id, iassignid', MUST_EXIST);

$collab = new \mod_iassign\group_collab($iassign, $cm, $course->id);
$userid = $USER->id; // always the logged student: never someone else's data

switch ($action) {
  case 'status':
    $collab->heartbeat($statement->id, $userid);
    if ($collab->mode() == \mod_iassign\group_collab::MODE_SCRIPT)
      $reply = $collab->script()->status($statement->id, $userid, optional_param('msgafter', 0, PARAM_INT));
    else
      $reply = $collab->status_data($statement->id, $userid);
    $reply['status'] = 'OK';
    break;

  case 'history': // one page of the version history ('offset', 'limit'); 'more' = there are older versions after this page
    $offset = max(0, optional_param('offset', 0, PARAM_INT));
    $limit = min(\mod_iassign\group_collab::HISTORY_LIMIT, max(1, optional_param('limit', 5, PARAM_INT)));
    $versions = $collab->history($statement->id, $userid, $offset, $limit + 1); // one extra just to know if there is more
    $more = count($versions) > $limit;
    $reply = array('status' => 'OK', 'versions' => array_slice($versions, 0, $limit), 'more' => $more);
    break;

  case 'version':
    $version = $collab->get_version($statement->id, $userid, required_param('stateid', PARAM_INT));
    $reply = $version ? array('status' => 'OK', 'content' => $version->answer) : array('status' => 'ERROR', 'error' => 'version');
    break;

  case 'versionraw': // the iLM loads this URL as its content (iLM_PARAM_Assignment) to preview a version: plain text, as ilm_security.php
    $version = $collab->get_version($statement->id, $userid, required_param('stateid', PARAM_INT));
    header('Content-Type: text/plain; charset=utf-8'); // not JSON: iVProg's $.get would hand an object instead of the text
    echo $version ? $version->answer : '';
    exit;

  case 'peerversionraw': // scripted collaboration: a teammate's newest version, loaded by the iLM in the read-only view
    $peerid = required_param('peerid', PARAM_INT);
    $version = false;
    if ($collab->mode() == \mod_iassign\group_collab::MODE_SCRIPT) {
      $version = $collab->script()->peer_version($statement->id, $userid, $peerid); // checks group and first attempt
      if ($version)
        $collab->trigger_event('peer_version_opened', $statement->id, $statement->id,
          array('source' => $version->source, 'versionid' => (int) $version->id, 'versiontime' => (int) $version->time),
          array('relateduserid' => $peerid));
      }
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate'); // the newest version changes: never cached
    echo $version ? $version->content : '';
    exit;

  case 'message': // scripted collaboration: a message to the student's group (checks channel, group and first attempt)
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $collab->mode() != \mod_iassign\group_collab::MODE_SCRIPT) {
      $reply = array('status' => 'ERROR', 'error' => 'action');
      break;
      }
    // PARAM_RAW: plain text kept as typed (PARAM_TEXT would drop parts like "a<b"); it is only shown escaped
    $reply = $collab->script()->post_message($statement->id, $userid, required_param('text', PARAM_RAW),
      optional_param('starter', '', PARAM_ALPHA));
    break;

  case 'gate': // scripted collaboration: message before submitting - checked again by the server on the submission itself
    if ($collab->mode() != \mod_iassign\group_collab::MODE_SCRIPT) {
      $reply = array('status' => 'ERROR', 'error' => 'action');
      break;
      }
    $gate = $collab->script()->gate($statement->id, $userid);
    if ($gate['blocked'] && optional_param('attempt', 0, PARAM_INT))
      $collab->trigger_event('submission_blocked', $statement->id, $statement->id, array(
        'source'          => 'client',
        'peerversiontime' => (int) $gate['peerversiontime'],
        'unlocked'        => $gate['unlocked'] ? 1 : 0));
    $reply = array('status' => 'OK', 'gate' => $gate);
    break;

  case 'restore': // 'direction': 'back' (older than the version the student had = restore) or 'forward' (newer = update)
    $direction = optional_param('direction', 'back', PARAM_ALPHA) === 'forward' ? 'forward' : 'back';
    $reply = $collab->restore($statement->id, $userid, required_param('stateid', PARAM_INT), $direction);
    break;

  case 'heartbeat': // research instrumentation: work sessions, same in both conditions
    $collab->heartbeat_session($statement->id, $userid, optional_param('active', 0, PARAM_INT) ? 1 : 0);
    $reply = array('status' => 'OK');
    break;

  case 'autosync': // research instrumentation: "Sync automatically" choice of the student (changes the treatment)
    $enabled = optional_param('enabled', 0, PARAM_INT) ? 1 : 0;
    $initial = optional_param('initial', 0, PARAM_INT) ? 1 : 0;
    // The choice belongs to the student's account (not to the browser): it survives logout/login, other browsers, etc.
    if (!$initial)
      set_user_preference(\mod_iassign\group_collab::AUTOSYNC_PREF, $enabled);
    $collab->trigger_event('autosync_changed', $statement->id, $statement->id, array(
      'enabled' => $enabled,
      'initial' => $initial));
    $reply = array('status' => 'OK');
    break;

  default:
    $reply = array('status' => 'ERROR', 'error' => 'action');
  }

header('Content-Type: application/json; charset=utf-8');
echo json_encode($reply);
