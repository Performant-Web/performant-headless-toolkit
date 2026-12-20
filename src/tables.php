<?php
/**
 * The three tables' columns and indexes as dbDelta() reads them: SPEC §9, and CORE C6 for the event log.
 * Read by Lifecycle when it creates the tables; kept apart so the class stays short.
 *
 * @package Performant\HeadlessToolkit
 */

defined( 'ABSPATH' ) || exit;

return array(
	'perfheadless_changes'   => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
created datetime NOT NULL,
reason varchar(10) NOT NULL,
object_type varchar(4) NOT NULL,
object_id bigint(20) unsigned NOT NULL DEFAULT 0,
paths text NOT NULL,
tags text NOT NULL,
state varchar(10) NOT NULL,
claimed datetime NULL DEFAULT NULL,
attempts tinyint(3) unsigned NOT NULL DEFAULT 0,
next_try datetime NULL DEFAULT NULL,
code smallint(5) unsigned NULL DEFAULT NULL,
kind varchar(10) NULL DEFAULT NULL,
detail varchar(255) NULL DEFAULT NULL,
ms int(10) unsigned NULL DEFAULT NULL,
sent datetime NULL DEFAULT NULL,
PRIMARY KEY  (id),
KEY state_next_try (state,next_try),
KEY object_state (object_type,object_id,state),
KEY created (created)',
	'perfheadless_redirects' => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
source_hash char(32) NOT NULL,
source text NOT NULL,
destination text NOT NULL,
destination_hash char(32) NOT NULL,
permanent tinyint(1) NOT NULL DEFAULT 1,
origin varchar(6) NOT NULL,
object_id bigint(20) unsigned NOT NULL DEFAULT 0,
created datetime NOT NULL,
PRIMARY KEY  (id),
UNIQUE KEY source_hash (source_hash),
KEY destination_hash (destination_hash),
KEY object_id (object_id),
KEY created (created)',
	'perfheadless_log'       => 'id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
created datetime NOT NULL,
type varchar(20) NOT NULL,
level varchar(10) NOT NULL,
message varchar(255) NOT NULL,
data text NOT NULL,
PRIMARY KEY  (id),
KEY created (created)',
);
