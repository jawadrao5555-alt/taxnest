<?php

// Called after lint, Laravel bootstrap, ownership and label checks under deploy flock.
// No unlink or cross-device copy fallback. On failure retain the last published cache.
if (PHP_SAPI !== 'cli' || $argc !== 3) {
    exit(1);
}
[, $pending, $active] = $argv;
if (! is_file($pending) || is_link($pending) || ! filesize($pending)
    || is_link($active) || stat($pending)['dev'] !== stat(dirname($active))['dev']
    || ! rename($pending, $active)) {
    exit(1);
}
