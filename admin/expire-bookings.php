#!/usr/bin/env php
<?php

/**
 * CLI runner to expire pending bookings, complete past stays, and apply file retention.
 *
 * Usage: php expire-bookings.php
 */

use App\Commands\ExpireBookingsCommand;

require_once __DIR__ . '/vendor/autoload.php';

$command = new ExpireBookingsCommand();
$ok = $command->execute();

exit($ok ? 0 : 1);
