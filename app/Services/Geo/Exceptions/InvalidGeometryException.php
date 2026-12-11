<?php

declare(strict_types=1);

namespace App\Services\Geo\Exceptions;

use InvalidArgumentException;

/**
 * A region boundary that cannot be used: too few points, crossing itself, out of
 * range coordinates. The message is written for the person drawing the region.
 */
class InvalidGeometryException extends InvalidArgumentException {}
