<?php
/**
 * Scripted collaboration: the student saved or submitted an answer equal to the one the iLM returned right after loading
 * (measured in the browser, see collab_script). It is stored and graded as usual, but does not unlock the teammates'
 * versions. objectid = {iassign_statement}.id; other['kind'] = 'save', 'submit' or 'blockedsubmit' (a submission
 * refused by the message rule and kept as a saved state).
 * See collab_event_base for the common 'other' data (iassign_statementid, groupsize, groupmode).
 *
 * @package   mod_iassign
 * @copyright iMath (http://www.matematica.br) and LInE (http://line.ime.usp.br) - Computer Science Dep. of IME-USP (Brazil)
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_iassign\event;

defined('MOODLE_INTERNAL') || die();

class attempt_without_content extends collab_event_base {

  protected function init () {
    $this->data['crud'] = 'c';
    $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    $this->data['objecttable'] = 'iassign_statement';
    }

  protected static function name_string () {
    return 'event_attempt_without_content';
    }

  public static function get_objectid_mapping () {
    return array('db' => 'iassign_statement', 'restore' => 'iassign_statement');
    }

  }
