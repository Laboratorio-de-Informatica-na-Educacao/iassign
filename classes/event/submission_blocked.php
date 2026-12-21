<?php
/**
 * Scripted collaboration: a submission was refused by the message rule (a teammate already had a version and the student
 * had not sent a message to the pair since then, see collab_script::gate()). objectid = {iassign_statement}.id;
 * other['source'] = 'client' (the "Submit" button, checked before sending) or 'server' (locallib.php!get_answer(): the
 * answer was kept as a saved state, other['stateid']); other['peerversiontime'] = when the first teammate version came
 * to exist; other['unlocked'] = 1 if the student had already made their first attempt.
 * See collab_event_base for the common 'other' data (iassign_statementid, groupsize, groupmode).
 *
 * @package   mod_iassign
 * @copyright iMath (http://www.matematica.br) and LInE (http://line.ime.usp.br) - Computer Science Dep. of IME-USP (Brazil)
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_iassign\event;

defined('MOODLE_INTERNAL') || die();

class submission_blocked extends collab_event_base {

  protected function init () {
    $this->data['crud'] = 'r';
    $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    $this->data['objecttable'] = 'iassign_statement';
    }

  protected static function name_string () {
    return 'event_submission_blocked';
    }

  public static function get_objectid_mapping () {
    return array('db' => 'iassign_statement', 'restore' => 'iassign_statement');
    }

  }
