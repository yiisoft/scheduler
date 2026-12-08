<?php

declare(strict_types=1);

/**
 * A program that ignores SIGTERM: it writes its process id to the file it is given and then
 * sleeps, for a test to see what becomes of it.
 *
 * @var list<string> $argv The file to write the process id to.
 */

pcntl_signal(\SIGTERM, \SIG_IGN);
file_put_contents($argv[1], (string) getmypid());

sleep(30);
