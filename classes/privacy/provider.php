<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Privacy API (Moodle 3.6+) of mod_iassign.
 *
 * Personal data kept by the plugin, all per activity ({iassign_statement}, inside one iAssign = one course module):
 *  - {iassign_submission}: the student's current answer, grade and status (teacher = who graded, authorid = who submitted)
 *  - {iassign_allsubmissions}: every submission, when the activity stores all of them
 *  - {iassign_submission_comment}: messages between the student and the teacher about a submission
 *  - {iassign_submission_state}: saved states ("Save" / version history; authorid = who saved)
 *  - {iassign_security}: the activity file handed to the student's iLM
 *  - {iassign_group_presence}: last moment the student had a group activity open
 *  - {iassign_session}: research instrumentation, work sessions of each student in each activity
 *  - {iassign_group_message}: scripted collaboration, messages written to the pair (3.0.18)
 *  - {iassign_log}: the plugin's own log (module context by cmid; cmid = 0 goes to the system context)
 *  - user preference iassign_group_autosync ("Sync automatically" in group activities)
 * Events go to the Moodle log store, covered by the core logstore provider.
 *
 * Deleting a user removes their own rows and zeroes the references to them kept in other people's rows
 * (authorid, teacher), so that the other students' work is kept.
 *
 * @package   mod_iassign
 * @copyright 2026 LInE - IME-USP
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_iassign\privacy;

defined('MOODLE_INTERNAL') || die();

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\user_preference_provider {

  /// Tables with one row per student and activity (iassign_statementid, userid)
  const STUDENT_TABLES = array('iassign_submission', 'iassign_allsubmissions', 'iassign_submission_state', 'iassign_security',
                               'iassign_group_presence', 'iassign_session', 'iassign_group_message');

  /// Columns of other people's rows that point to a user (zeroed when that user is deleted)
  const REFERENCES = array('iassign_submission' => array('teacher', 'authorid'), 'iassign_allsubmissions' => array('authorid'),
                           'iassign_submission_state' => array('authorid'));

  public static function get_metadata (collection $collection) : collection {
    $fields = array(
      'iassign_submission'         => array('iassign_statementid', 'userid', 'timecreated', 'timemodified', 'grade', 'previous_grade',
                                            'teacher', 'answer', 'experiment', 'status', 'authorid', 'contenttime'),
      'iassign_allsubmissions'     => array('iassign_statementid', 'userid', 'timecreated', 'grade', 'answer', 'authorid'),
      'iassign_submission_comment' => array('iassign_submissionid', 'comment_authorid', 'timecreated', 'comment', 'return_status',
                                            'receiver'),
      'iassign_submission_state'   => array('iassign_statementid', 'userid', 'timecreated', 'answer', 'authorid', 'hascontent'),
      'iassign_security'           => array('iassign_statementid', 'userid', 'file', 'timecreated', 'view'),
      'iassign_group_presence'     => array('iassign_statementid', 'userid', 'timemodified'),
      'iassign_session'            => array('iassign_statementid', 'userid', 'groupsize', 'timestart', 'timeend', 'activeseconds'),
      'iassign_group_message'      => array('iassign_statementid', 'groupid', 'userid', 'message', 'starter', 'timecreated'),
      'iassign_log'                => array('time', 'userid', 'ip', 'course', 'cmid', 'ilmid', 'action', 'info', 'language',
                                            'user_agent', 'javascript', 'java'));
    foreach ($fields as $table => $list) {
      $described = array();
      foreach ($list as $field)
        $described[$field] = 'privacy:metadata:' . $table . ':' . $field;
      $collection->add_database_table($table, $described, 'privacy:metadata:' . $table);
      }
    $collection->add_user_preference(\mod_iassign\group_collab::AUTOSYNC_PREF, 'privacy:metadata:preference:autosync');
    return $collection;
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Where the data is

  /// FROM/JOIN from a table with iassign_statementid (alias t) to the module context (alias ctx)
  protected static function context_join () {
    return " JOIN {iassign_statement} s ON s.id = t.iassign_statementid
             JOIN {course_modules} cm ON cm.instance = s.iassignid
             JOIN {modules} m ON m.id = cm.module AND m.name = 'iassign'
             JOIN {context} ctx ON ctx.instanceid = cm.id AND ctx.contextlevel = " . CONTEXT_MODULE;
    }

  public static function get_contexts_for_userid (int $userid) : contextlist {
    global $DB;
    $contextlist = new contextlist();
    $params = array('userid' => $userid);
    foreach (self::STUDENT_TABLES as $table)
      $contextlist->add_from_sql("SELECT ctx.id FROM {" . $table . "} t" . self::context_join() . " WHERE t.userid = :userid", $params);
    foreach (self::REFERENCES as $table => $columns)
      foreach ($columns as $column)
        $contextlist->add_from_sql("SELECT ctx.id FROM {" . $table . "} t" . self::context_join() . " WHERE t." . $column . " = :userid",
          $params);
    $contextlist->add_from_sql("SELECT ctx.id FROM {iassign_submission_comment} c
                                  JOIN {iassign_submission} t ON t.id = c.iassign_submissionid" . self::context_join() .
                               " WHERE c.comment_authorid = :userid", $params);
    $contextlist->add_from_sql("SELECT ctx.id FROM {iassign_log} l
                                  JOIN {context} ctx ON ctx.instanceid = l.cmid AND ctx.contextlevel = " . CONTEXT_MODULE . "
                                 WHERE l.userid = :userid AND l.cmid > 0", $params);
    if ($DB->record_exists('iassign_log', array('userid' => $userid, 'cmid' => 0)))
      $contextlist->add_system_context();
    return $contextlist;
    }

  public static function get_users_in_context (userlist $userlist) {
    $context = $userlist->get_context();
    if ($context->contextlevel == CONTEXT_SYSTEM) {
      $userlist->add_from_sql('userid', "SELECT userid FROM {iassign_log} WHERE cmid = 0", array());
      return;
      }
    if ($context->contextlevel != CONTEXT_MODULE)
      return;
    $params = array('contextid' => $context->id);
    foreach (self::STUDENT_TABLES as $table)
      $userlist->add_from_sql('userid', "SELECT t.userid FROM {" . $table . "} t" . self::context_join() . " WHERE ctx.id = :contextid",
        $params);
    foreach (self::REFERENCES as $table => $columns)
      foreach ($columns as $column)
        $userlist->add_from_sql($column, "SELECT t." . $column . " FROM {" . $table . "} t" . self::context_join() .
                                         " WHERE ctx.id = :contextid AND t." . $column . " > 0", $params);
    $userlist->add_from_sql('comment_authorid', "SELECT c.comment_authorid FROM {iassign_submission_comment} c
                                                   JOIN {iassign_submission} t ON t.id = c.iassign_submissionid" .
                                                self::context_join() . " WHERE ctx.id = :contextid AND c.comment_authorid > 0", $params);
    $userlist->add_from_sql('userid', "SELECT userid FROM {iassign_log} WHERE cmid = :cmid", array('cmid' => $context->instanceid));
    }

  /// The activities ({iassign_statement}, by id) of the iAssign of a module context
  protected static function statements (\context $context) {
    global $DB;
    if ($context->contextlevel != CONTEXT_MODULE)
      return array();
    $cm = get_coursemodule_from_id('iassign', $context->instanceid);
    if (!$cm)
      return array();
    return $DB->get_records('iassign_statement', array('iassignid' => $cm->instance), 'position, id', 'id, name');
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Export

  public static function export_user_data (approved_contextlist $contextlist) {
    global $DB;
    $userid = $contextlist->get_user()->id;
    foreach ($contextlist->get_contexts() as $context) {
      if ($context->contextlevel == CONTEXT_SYSTEM) {
        self::export_logs($context, $userid, array('userid' => $userid, 'cmid' => 0));
        continue;
        }
      foreach (self::statements($context) as $statement) {
        $subcontext = array(get_string('privacy:activity', 'iassign', format_string($statement->name)));
        $data = array();
        foreach (self::STUDENT_TABLES as $table) {
          $rows = $DB->get_records($table, array('iassign_statementid' => $statement->id, 'userid' => $userid), 'id');
          if ($rows)
            $data[$table] = array_values(array_map(array(self::class, 'transform_row'), $rows));
          }
        // References to the user in other people's rows (graded, submitted or saved for them)
        foreach (self::REFERENCES as $table => $columns)
          foreach ($columns as $column) {
            $rows = $DB->get_records_select($table, "iassign_statementid = ? AND " . $column . " = ? AND userid <> ?",
              array($statement->id, $userid, $userid), 'id', 'id, userid, timecreated');
            if ($rows)
              $data[$table . '_as_' . $column] = array_values(array_map(array(self::class, 'transform_row'), $rows));
            }
        // Comments on the user's submission, and comments the user wrote
        $comments = $DB->get_records_sql("SELECT c.* FROM {iassign_submission_comment} c
                                            JOIN {iassign_submission} t ON t.id = c.iassign_submissionid
                                           WHERE t.iassign_statementid = ? AND (t.userid = ? OR c.comment_authorid = ?)
                                        ORDER BY c.id", array($statement->id, $userid, $userid));
        if ($comments)
          $data['iassign_submission_comment'] = array_values(array_map(array(self::class, 'transform_row'), $comments));
        if ($data)
          writer::with_context($context)->export_data($subcontext, (object) $data);
        }
      self::export_logs($context, $userid, array('userid' => $userid, 'cmid' => $context->instanceid));
      }
    }

  protected static function export_logs (\context $context, $userid, $conditions) {
    global $DB;
    $rows = $DB->get_records('iassign_log', $conditions, 'time, id');
    if ($rows)
      writer::with_context($context)->export_data(array(get_string('privacy:logs', 'iassign')),
        (object) array('iassign_log' => array_values(array_map(array(self::class, 'transform_row'), $rows))));
    }

  /// A row as exported: dates readable, ids of the row itself dropped
  public static function transform_row ($row) {
    $row = (array) $row;
    unset($row['id']);
    foreach (array('timecreated', 'timemodified', 'timestart', 'timeend', 'time', 'contenttime') as $field)
      if (!empty($row[$field]))
        $row[$field] = transform::datetime($row[$field]);
    return (object) $row;
    }

  public static function export_user_preferences (int $userid) {
    $value = get_user_preferences(\mod_iassign\group_collab::AUTOSYNC_PREF, null, $userid);
    if ($value !== null)
      writer::export_user_preference('mod_iassign', \mod_iassign\group_collab::AUTOSYNC_PREF, transform::yesno($value),
        get_string('privacy:metadata:preference:autosync', 'iassign'));
    }

  // ---------------------------------------------------------------------------------------------------------------
  // Deletion

  public static function delete_data_for_all_users_in_context (\context $context) {
    global $DB;
    if ($context->contextlevel == CONTEXT_SYSTEM) {
      $DB->delete_records('iassign_log', array('cmid' => 0));
      return;
      }
    $statements = self::statements($context);
    if ($statements) {
      list($insql, $params) = $DB->get_in_or_equal(array_keys($statements));
      $DB->delete_records_select('iassign_submission_comment', 'iassign_submissionid IN (SELECT id FROM {iassign_submission}
                                                                 WHERE iassign_statementid ' . $insql . ')', $params);
      foreach (self::STUDENT_TABLES as $table)
        $DB->delete_records_select($table, 'iassign_statementid ' . $insql, $params);
      }
    if ($context->contextlevel == CONTEXT_MODULE)
      $DB->delete_records('iassign_log', array('cmid' => $context->instanceid));
    }

  public static function delete_data_for_user (approved_contextlist $contextlist) {
    $userid = $contextlist->get_user()->id;
    foreach ($contextlist->get_contexts() as $context)
      self::delete_users($context, array($userid));
    }

  public static function delete_data_for_users (approved_userlist $userlist) {
    self::delete_users($userlist->get_context(), $userlist->get_userids());
    }

  /// Removes the rows of $userids in $context and zeroes the references to them in other people's rows
  protected static function delete_users (\context $context, array $userids) {
    global $DB;
    if (!$userids)
      return;
    list($usql, $uparams) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
    if ($context->contextlevel == CONTEXT_SYSTEM) {
      $DB->delete_records_select('iassign_log', 'cmid = 0 AND userid ' . $usql, $uparams);
      return;
      }
    $statements = self::statements($context);
    if ($statements) {
      list($ssql, $sparams) = $DB->get_in_or_equal(array_keys($statements), SQL_PARAMS_NAMED, 's');
      $params = $uparams + $sparams;
      // Comments: on their submissions, and the ones they wrote
      $DB->delete_records_select('iassign_submission_comment', 'iassign_submissionid IN (SELECT id FROM {iassign_submission}
                                   WHERE iassign_statementid ' . $ssql . ' AND userid ' . $usql . ')', $params);
      list($usql2, $uparams2) = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'v');
      $DB->delete_records_select('iassign_submission_comment', 'comment_authorid ' . $usql2 . ' AND iassign_submissionid IN
                                   (SELECT id FROM {iassign_submission} WHERE iassign_statementid ' . $ssql . ')', $uparams2 + $sparams);
      foreach (self::STUDENT_TABLES as $table)
        $DB->delete_records_select($table, 'iassign_statementid ' . $ssql . ' AND userid ' . $usql, $params);
      foreach (self::REFERENCES as $table => $columns)
        foreach ($columns as $column)
          $DB->set_field_select($table, $column, 0, 'iassign_statementid ' . $ssql . ' AND ' . $column . ' ' . $usql, $params);
      }
    if ($context->contextlevel == CONTEXT_MODULE)
      $DB->delete_records_select('iassign_log', 'cmid = :cmid AND userid ' . $usql, $uparams + array('cmid' => $context->instanceid));
    }

  }
