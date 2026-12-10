<?php

namespace App\Domain\Events;

use DomainException;

/** A rule of events and registration was broken, with a plain message saying what to do instead. */
final class EventException extends DomainException {}
