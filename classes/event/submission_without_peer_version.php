<?php
/**
 * Scripted collaboration: the student submitted while no teammate had a version yet - so the message rule did not apply
 * (the submission is allowed). objectid = {iassign_statement}.id; other['requiremessage'] = 1 if "Require a message
 * before submitting" was on (with the message channel).
 * See collab_event_base for the common 'other' data (iassign_statementid, groupsize, groupmode).
 *
 * @package   mod_iassign
 * @copyright iMath (http://www.matematica.br) and LInE (http://line.ime.usp.br) - Computer Science Dep. of IME-USP (Brazil)
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_iassign\event;

defined('MOODLE_INTERNAL') || die();

class submission_without_peer_version extends collab_event_base {

  protected function init () {
    $this->data['crud'] = 'c';
    $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    $this->data['objecttable'] = 'iassign_statement';
    }

  protected static function name_string () {
    return 'event_submission_without_peer_version';
    }

  public static function get_objectid_mapping () {
    return array('db' => 'iassign_statement', 'restore' => 'iassign_statement');
    }

  }
