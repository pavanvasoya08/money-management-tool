<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use RuntimeException;

/** Thrown at a worker checkpoint when a person cancelled the running job. */
final class JobCancelled extends RuntimeException
{
}
