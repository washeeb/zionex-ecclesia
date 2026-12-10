<?php

namespace App\Domain\Giving;

use DomainException;

/** A giving rule was broken; the message is for the person (422 on the API). */
final class GivingException extends DomainException {}
