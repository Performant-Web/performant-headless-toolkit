<?php
/**
 * Base for tests that run against the headless lab (SPEC §12).
 *
 * @package Performant\HeadlessToolkit
 */

namespace Performant\HeadlessToolkit\Tests;

use WP_UnitTestCase;

/**
 * Starts the lab before each test and stops it after.
 */
abstract class LabTestCase extends WP_UnitTestCase {

	/**
	 * Start the lab.
	 */
	public function set_up() {
		parent::set_up();
		Lab::start();
	}

	/**
	 * Stop the lab.
	 */
	public function tear_down() {
		Lab::stop();
		parent::tear_down();
	}

	/**
	 * Every row of the admin list table has one primary cell with a toggle, and every other cell is labelled with its heading (WordPress's responsive list-table pattern, so it reads at 390 px).
	 *
	 * @param string $html The rendered page.
	 * @param int    $rows How many body rows the table should have.
	 */
	protected function assert_list_table_labels( string $html, int $rows ): void {
		libxml_use_internal_errors( true );
		$doc = new \DOMDocument();
		$doc->loadHTML( '<?xml encoding="utf-8" ?>' . $html );
		libxml_clear_errors();
		$xpath = new \DOMXPath( $doc );
		$table = '//table[contains(concat(" ", normalize-space(@class), " "), " wp-list-table ")]';

		$heads     = array();
		$primaries = array();
		foreach ( $xpath->query( $table . '/thead/tr/th' ) as $i => $th ) {
			$heads[] = trim( $th->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- a DOM property.
			if ( false !== strpos( $th->getAttribute( 'class' ), 'column-primary' ) ) {
				$primaries[] = $i;
			}
		}
		// Core hides every heading after the primary one below 782 px, so the primary heading must be marked too.
		$this->assertSame( array( 0 ), $primaries, 'Exactly the first heading is column-primary.' );
		$body = $xpath->query( $table . '/tbody/tr' );
		$this->assertSame( $rows, $body->length, 'Body rows.' );
		foreach ( $body as $tr ) {
			$cells = $xpath->query( './td', $tr );
			$this->assertSame( count( $heads ), $cells->length, 'One cell per heading.' );
			foreach ( $cells as $i => $td ) {
				if ( 0 === $i ) {
					$this->assertStringContainsString( 'column-primary', $td->getAttribute( 'class' ) );
					$this->assertSame( 1, $xpath->query( './button[contains(@class, "toggle-row")]', $td )->length, 'Primary cell has the toggle.' );
					continue;
				}
				$this->assertSame( $heads[ $i ], $td->getAttribute( 'data-colname' ), "Cell {$i} is labelled." );
			}
		}
	}
}
