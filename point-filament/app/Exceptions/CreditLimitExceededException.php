<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a customer or supplier document would leave more outstanding
 * than the party's credit limit allows — a RuntimeException so every existing
 * generic `catch (RuntimeException $e)` checkout handler (POS, Sales Order,
 * GRN confirm) already surfaces its message correctly without change.
 */
class CreditLimitExceededException extends RuntimeException {}
