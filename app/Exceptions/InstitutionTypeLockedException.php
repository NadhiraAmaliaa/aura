<?php

namespace App\Exceptions;

use LogicException;

/**
 * A change to an institution type (Jenis Institusi) that would leave data
 * invalid: changing a built-in type, changing whether a type in use has study
 * programs, or deleting a type that is still in use.
 *
 * The model refuses such changes whatever the caller. Forms validate first and
 * show their own message, so this is a safety net that carries a user-safe
 * Indonesian message.
 */
class InstitutionTypeLockedException extends LogicException {}
