<?php

namespace App\Domain\Staff;

use DomainException;

/** A staff change that is not allowed, with a plain message for the person. */
final class StaffException extends DomainException {}
