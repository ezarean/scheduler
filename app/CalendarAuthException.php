<?php
declare(strict_types=1);

/** The provider rejected our saved sign-in (revoked/expired): the user must reconnect. */
final class CalendarAuthException extends RuntimeException
{
}
