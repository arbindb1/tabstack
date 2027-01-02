<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The database or schema chosen in the workspace no longer exists.
 */
class MissingSchemaException extends RuntimeException {}
