<?php
/**
 * Scripted collaboration: the server delivered a teammate's version to the student's read-only view (group panel).
 * objectid = {iassign_statement}.id; relateduserid = the teammate; other['source'] = 'state' (a saved version) or
 * 'submission'; other['versionid'] = {iassign_submission_state}.id or {iassign_submission}.id; other['versiontime'] =
 * when that version was saved/submitted.
 * See collab_event_base for the common 'other' data (iassign_statementid, groupsize, groupmode).
 *
 * @package   mod_iassign
 * @copyright iMath (http://www.matematica.br) and LInE (http://line.ime.usp.br) - Computer Science Dep. of IME-USP (Brazil)
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_iassign\event;

defined('MOODLE_INTERNAL') || die();

class peer_version_opened extends collab_event_base {

  protected function init () {
    $this->data['crud'] = 'r';
    $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    $this->data['objecttable'] = 'iassign_statement';
    }

  protected static function name_string () {
    return 'event_peer_version_opened';
    }

  public static function get_objectid_mapping () {
    return array('db' => 'iassign_statement', 'restore' => 'iassign_statement');
    }

  }
