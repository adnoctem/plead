<?php

declare(strict_types=1);

namespace App\Template;

/**
 * A requested render language has no translation catalog. The inbox turns
 * this into a failed file (with an error sidecar) instead of retrying it
 * forever; CLI commands surface it as a normal error.
 */
final class UnknownLanguageException extends \RuntimeException {}
