<?php

declare(strict_types=1);

/**
 * A program that starts another and stays around: it runs the PHP script it is given in a
 * process of its own and then sleeps. A SIGTERM ends it and not necessarily what it started.
 *
 * @var list<string> $argv The script to run, then its arguments.
 */

$null = ['file', '/dev/null', 'r+'];
$started = proc_open([\PHP_BINARY, ...\array_slice($argv, 1)], [$null, $null, $null], $pipes);

sleep(30);
