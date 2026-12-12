<?php

namespace App\Gnucash\Write;

use RuntimeException;

/** The transaction changed since the editor loaded it. */
class ConflictDetected extends RuntimeException {}
