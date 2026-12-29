<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\ASN1\Exception;

/**
 * Exception thrown when an input decodes more elements than Element::setMaxElements() allows.
 *
 * Code that turns a DecodeException into another outcome, such as a fallback or an exception of another type, lets
 * this one through, so that the refusal of an input is never mistaken for a malformed value. Path and attribute
 * certificate validation are the exception: they report it as a validation failure, with this one as previous.
 */
final class TooManyElementsException extends DecodeException
{
}
