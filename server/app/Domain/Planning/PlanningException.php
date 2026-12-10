<?php

namespace App\Domain\Planning;

use DomainException;

/** A rule of service planning or rotas was broken, with a plain message saying what to do instead. */
final class PlanningException extends DomainException {}
