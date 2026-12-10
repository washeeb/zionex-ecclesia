<?php

namespace App\Domain\Groups;

use DomainException;

/** A rule of groups and ministries was broken, with a plain message saying what to do instead. */
final class GroupException extends DomainException {}
