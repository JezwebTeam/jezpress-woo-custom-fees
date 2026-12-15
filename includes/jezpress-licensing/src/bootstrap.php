<?php
/**
 * Loads this copy of the library. Required by JezPress_Licensing_Versions::load()
 * only, and only for the newest copy on the site.
 *
 * @package JezPress\Licensing
 * @since   1.0.0
 */

declare(strict_types=1);

namespace JezPress\Licensing;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-api.php';
require_once __DIR__ . '/class-legacy-record.php';
require_once __DIR__ . '/class-client.php';
require_once __DIR__ . '/class-admin.php';
require_once __DIR__ . '/class-cli-command.php';
require_once __DIR__ . '/class-library.php';

Library::boot();
