<?php
/**
 * Scripted collaboration: the student's first attempt (a save or submission with content) unlocked the teammates'
 * versions in the group panel. objectid = {iassign_statement}.id; other['trigger'] = 'save', 'submit' or
 * 'blockedsubmit' (a submission refused by the message rule and kept as a saved state); other['peerswithversion'] =
 * how many teammates already had a version at that moment.
 * See collab_event_base for the common 'other' data (iassign_statementid, groupsize, groupmode).
 *
 * @package   mod_iassign
 * @copyright iMath (http://www.matematica.br) and LInE (http://line.ime.usp.br) - Computer Science Dep. of IME-USP (Brazil)
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_iassign\event;

defined('MOODLE_INTERNAL') || die();

class peer_version_unlocked extends collab_event_base {

  protected function init () {
    $this->data['crud'] = 'r';
    $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    $this->data['objecttable'] = 'iassign_statement';
    }

  protected static function name_string () {
    return 'event_peer_version_unlocked';
    }

  public static function get_objectid_mapping () {
    return array('db' => 'iassign_statement', 'restore' => 'iassign_statement');
    }

  }
