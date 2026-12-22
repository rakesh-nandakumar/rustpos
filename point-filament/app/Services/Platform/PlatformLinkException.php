<?php

namespace App\Services\Platform;

use RuntimeException;

/** Carries only operator-safe text: never a host, account, schema or SQL fragment. */
final class PlatformLinkException extends RuntimeException {}
