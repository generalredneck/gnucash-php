<?php

namespace App\Gnucash\Write;

use RuntimeException;

/** Someone other than this app holds the GnuCash lock. */
class BookLocked extends RuntimeException {}
