<?php

namespace App\Domain\Members;

use DomainException;

/** A change to members, households, the journey or follow-ups that is not allowed, with a plain message. */
final class MemberException extends DomainException {}
