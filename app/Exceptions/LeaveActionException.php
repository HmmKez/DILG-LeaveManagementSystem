<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown when a leave/CTO action is not allowed in the request's current state
 * (e.g. cancelling twice, restoring without enough balance). The message is
 * safe to show to the user.
 */
class LeaveActionException extends RuntimeException
{
}
