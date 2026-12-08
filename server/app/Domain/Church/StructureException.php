<?php

namespace App\Domain\Church;

use DomainException;

/** A change to the church structure that is not allowed, with a plain message for the person. */
final class StructureException extends DomainException {}
