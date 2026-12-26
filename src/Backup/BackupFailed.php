<?php

namespace Nevela\Laravel\Backup;

use RuntimeException;

/** A backup or a restore that couldn't be done, with a message for whoever asked. */
final class BackupFailed extends RuntimeException {}
