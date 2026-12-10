<?php

namespace App\Domain\Care;

use DomainException;

/** A rule of pastoral care or prayer requests was broken, with a plain message saying what to do instead. */
final class CareException extends DomainException {}
