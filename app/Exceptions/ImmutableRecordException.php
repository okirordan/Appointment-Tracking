<?php

namespace App\Exceptions;

use LogicException;

/** Thrown when code tries to change or remove an append-only record. */
class ImmutableRecordException extends LogicException {}
