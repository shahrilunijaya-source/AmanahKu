<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * A Settings count could not be read. Already logged once where the count failed, so
 * the row that needs it shows "–" without a second log line.
 */
final class SettingsCountUnavailable extends RuntimeException {}
