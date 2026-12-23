<?php
/**
 * Test-only: forces the classic editor (no Classic Editor plugin is installed in the sandbox).
 * tests/e2e/preview.spec.ts copies it into mu-plugins and removes it afterwards.
 *
 * @package Performant\HeadlessToolkit
 */

add_filter( 'use_block_editor_for_post', '__return_false', 100 );
