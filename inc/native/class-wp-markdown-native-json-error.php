<?php
/** A JSON scalar operation that the native executor could not complete. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WP_Markdown_Native_JSON_Error extends DomainException {}
