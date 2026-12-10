<?php

namespace App\Domain\Messages\Gateways;

use RuntimeException;

/** The provider refused one message (a wrong number, say); the others in the batch go on. */
final class BadNumber extends RuntimeException {}
