<?php

namespace ElgiborSolution\Support\Exceptions;

use RuntimeException;

/** The app still uses a config shape removed in a package major (fails at boot, never silently). */
class LegacyConfigException extends RuntimeException
{
}
