<?php
/**
 * Scripted collaboration: a student sent a message to their group (pair) in the group panel.
 * objectid = {iassign_group_message}.id; other['starter'] = key of the sentence starter used ('' = none, see
 * collab_script::STARTERS); other['length'] = length of the text in characters; other['groupid'] = the group.
 * The text itself is not logged: it is in {iassign_group_message}.
 * See collab_event_base for the common 'other' data (iassign_statementid, groupsize, groupmode).
 *
 * @package   mod_iassign
 * @copyright iMath (http://www.matematica.br) and LInE (http://line.ime.usp.br) - Computer Science Dep. of IME-USP (Brazil)
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_iassign\event;

defined('MOODLE_INTERNAL') || die();

class group_message_sent extends collab_event_base {

  protected function init () {
    $this->data['crud'] = 'c';
    $this->data['edulevel'] = self::LEVEL_PARTICIPATING;
    $this->data['objecttable'] = 'iassign_group_message';
    }

  protected static function name_string () {
    return 'event_group_message_sent';
    }

  public static function get_objectid_mapping () {
    return array('db' => 'iassign_group_message', 'restore' => 'iassign_group_message');
    }

  public static function get_other_mapping () {
    $mapping = parent::get_other_mapping();
    $mapping['groupid'] = array('db' => 'groups', 'restore' => 'group');
    return $mapping;
    }

  }
