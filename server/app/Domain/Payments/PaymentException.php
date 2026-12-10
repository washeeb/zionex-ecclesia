<?php

namespace App\Domain\Payments;

/** A payment could not be started or checked; the message is in plain words for the person in front of the screen. */
final class PaymentException extends \DomainException {}
