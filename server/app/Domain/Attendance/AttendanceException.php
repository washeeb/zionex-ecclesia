<?php

namespace App\Domain\Attendance;

use DomainException;

/** A rule of services, check-in or children's check-in was broken, with a plain message saying what to do instead. */
final class AttendanceException extends DomainException {}
