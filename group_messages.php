<?php
/**
 * Scripted collaboration ("Colaboração com roteiro"): the pair messages of all groups in one activity of an iAssign,
 * read only, for whoever can grade it (mod/iassign:evaluateiassign). The messages are written by the students in the
 * group panel of the activity (see classes/collab_script.php, {iassign_group_message}).
 *
 * Linked from the "Reports" menu of the iAssign (locallib.php!print_main_menu()) and from a student's submission
 * (action=viewsubmission, with the student's group selected).
 *
 * Parameters: cmid; statementid = the activity ({iassign_statement}; default: the first one); groupid (0 = all groups).
 *
 * @package   mod_iassign
 * @copyright iMath (http://www.matematica.br) and LInE (http://line.ime.usp.br) - Computer Science Dep. of IME-USP (Brazil)
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');

$cmid        = required_param('cmid', PARAM_INT);
$statementid = optional_param('statementid', 0, PARAM_INT);
$groupid     = optional_param('groupid', 0, PARAM_INT);

$cm = get_coursemodule_from_id('iassign', $cmid, 0, false, MUST_EXIST);
$course = get_course($cm->course);
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/iassign:evaluateiassign', $context);

$iassign = $DB->get_record('iassign', array('id' => $cm->instance), '*', MUST_EXIST);
$statements = $DB->get_records('iassign_statement', array('iassignid' => $iassign->id), 'position ASC, id ASC', 'id, name');
if (!isset($statements[$statementid]))
  $statementid = $statements ? (int) key($statements) : 0;

$PAGE->set_url(new moodle_url('/mod/iassign/group_messages.php',
  array('cmid' => $cm->id, 'statementid' => $statementid, 'groupid' => $groupid)));
$PAGE->set_context($context);
$PAGE->set_title(format_string($iassign->name) . ': ' . get_string('group_messages_report', 'iassign'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->navbar->add(get_string('group_messages_report', 'iassign'));

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('group_messages_report', 'iassign'));

if (\mod_iassign\group_collab::mode_of($iassign) != \mod_iassign\group_collab::MODE_SCRIPT)
  echo $OUTPUT->notification(get_string('group_messages_notscripted', 'iassign'), 'info');

// Choose the activity and the group (the groups of the activity's grouping)
$baseurl = new moodle_url('/mod/iassign/group_messages.php', array('cmid' => $cm->id, 'groupid' => $groupid));
$options = array();
foreach ($statements as $statement)
  $options[$statement->id] = format_string($statement->name);
$select = new single_select($baseurl, 'statementid', $options, $statementid, null);
$select->set_label(get_string('group_messages_activity', 'iassign') . ' ');
echo html_writer::div($OUTPUT->render($select), 'mb-2');

$groups = groups_get_all_groups($course->id, 0, !empty($cm->groupingid) ? $cm->groupingid : 0);
$options = array(0 => get_string('group_messages_allgroups', 'iassign'));
foreach ($groups as $group)
  $options[$group->id] = format_string($group->name);
$select = new single_select(new moodle_url('/mod/iassign/group_messages.php',
  array('cmid' => $cm->id, 'statementid' => $statementid)), 'groupid', $options, $groupid, null);
$select->set_label(get_string('group_messages_group', 'iassign') . ' ');
echo html_writer::div($OUTPUT->render($select), 'mb-3');

$rows = $statementid ? \mod_iassign\collab_script::message_rows($statementid, $groupid) : array();
if (!$rows) {
  echo $OUTPUT->notification(get_string('group_messages_none', 'iassign'), 'info');
  echo $OUTPUT->footer();
  exit;
  }

// Author names and starter labels (keys stored in {iassign_group_message}.starter, texts of the current language)
$userids = array();
foreach ($rows as $row)
  $userids[$row->userid] = (int) $row->userid;
$names = array();
foreach (\mod_iassign\group_collab::users_by_id(array_values($userids)) as $user)
  $names[$user->id] = fullname($user);
$starters = \mod_iassign\collab_script::starters();

// One table per group, oldest message first
$bygroup = array();
foreach ($rows as $row)
  $bygroup[$row->groupid][] = $row;
foreach ($bygroup as $gid => $messages) {
  $groupname = isset($groups[$gid]) ? format_string($groups[$gid]->name)
    : (groups_get_group_name($gid) ? format_string(groups_get_group_name($gid)) : get_string('group_messages_unknown_group', 'iassign', $gid));
  echo $OUTPUT->heading($groupname, 3);
  echo html_writer::tag('p', get_string('group_messages_count', 'iassign', count($messages)), array('class' => 'text-muted small'));

  $table = new html_table();
  $table->attributes['class'] = 'generaltable';
  $table->head = array(get_string('group_messages_time', 'iassign'), get_string('group_messages_author', 'iassign'),
    get_string('group_messages_starter', 'iassign'), get_string('group_messages_text', 'iassign'));
  foreach ($messages as $message) {
    $starter = $message->starter === '' ? get_string('group_messages_nostarter', 'iassign')
      : (isset($starters[$message->starter]) ? $starters[$message->starter] : $message->starter);
    $table->data[] = array(
      userdate($message->timecreated, get_string('strftimedatetimeshort', 'langconfig')),
      s(isset($names[$message->userid]) ? $names[$message->userid] : $message->userid),
      s($starter),
      \mod_iassign\collab_script::format_message($message->message, $context));
    }
  echo html_writer::table($table);
  }

echo $OUTPUT->footer();
