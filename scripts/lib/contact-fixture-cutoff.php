<?php

declare(strict_types=1);

// The resolver accepts only pre-noon cutoffs. With these two choices the next
// boundary is at least 5.5 hours away, including seeds near midnight or 06:00.
return static function (DateTimeInterface $localSeed): string {
    $hour = (int) $localSeed->format('H');

    return $hour < 6 || $hour >= 18 ? '11:30' : '00:00';
};
