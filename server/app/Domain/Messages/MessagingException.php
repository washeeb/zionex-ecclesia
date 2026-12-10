<?php

namespace App\Domain\Messages;

use DomainException;

/** A rule of messaging was broken, or a provider refused: a plain message saying what to do. */
final class MessagingException extends DomainException {}
