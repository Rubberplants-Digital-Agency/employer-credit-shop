<?php

namespace ECS\Vendor\Safe;

use ECS\Vendor\Safe\Exceptions\GmpException;

/**
 * @param \GMP|int|string $seed
 *
 */
function gmp_random_seed($seed): void
{
    error_clear_last();
    $safeResult = \gmp_random_seed($seed);
}
