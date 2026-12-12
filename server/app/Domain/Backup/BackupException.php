<?php

namespace App\Domain\Backup;

use DomainException;

/** A backup that cannot be made, checked or put back, with plain words on what to do. */
final class BackupException extends DomainException {}
