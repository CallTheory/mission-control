<?php

declare(strict_types=1);

namespace App\Services\Geo\Exceptions;

/**
 * The geocoder could not answer: not configured, switched off, key rejected, daily
 * limit reached, rate limited, or the service failed or timed out. Nothing is wrong
 * with the address.
 */
class GeocoderUnavailableException extends GeocodingException {}
