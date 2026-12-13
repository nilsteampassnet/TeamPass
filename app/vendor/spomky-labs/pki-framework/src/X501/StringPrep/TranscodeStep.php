<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X501\StringPrep;

use function in_array;
use LogicException;
use function preg_match;
use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\X501\StringPrep\Exception\StringPreparationException;
use function sprintf;

/**
 * Implements 'Transcode' step of the Internationalized String Preparation as specified by RFC 4518.
 *
 * @see https://tools.ietf.org/html/rfc4518#section-2.1
 */
final class TranscodeStep implements PrepareStep
{
    /**
     * Supported ASN.1 types.
     *
     * @var array<int>
     */
    private const SUPPORTED_TYPES = [
        Element::TYPE_UTF8_STRING,
        Element::TYPE_PRINTABLE_STRING,
        Element::TYPE_BMP_STRING,
        Element::TYPE_UNIVERSAL_STRING,
        Element::TYPE_T61_STRING,
        Element::TYPE_IA5_STRING,
        Element::TYPE_VISIBLE_STRING,
    ];

    /**
     * @param int $_type ASN.1 type tag of the string
     */
    private function __construct(
        private readonly int $_type
    ) {
    }

    public static function create(int $_type): self
    {
        return new self($_type);
    }

    /**
     * Check whether transcoding from given ASN.1 type tag is supported.
     *
     * @param int $type ASN.1 type tag
     */
    public static function isTypeSupported(int $type): bool
    {
        return in_array($type, self::SUPPORTED_TYPES, true);
    }

    /**
     * @param string $string String to prepare
     *
     * @throws StringPreparationException If an ASCII string type carries an octet outside ASCII.
     * @return string UTF-8 encoded string
     */
    public function apply(string $string): string
    {
        switch ($this->_type) {
            // UTF-8 string as is
            case Element::TYPE_UTF8_STRING:
                // PrintableString maps directly to UTF-8
            case Element::TYPE_PRINTABLE_STRING:
                return $string;
                // IA5String and VisibleString are ASCII, which is UTF-8 as is
            case Element::TYPE_IA5_STRING:
            case Element::TYPE_VISIBLE_STRING:
                if (preg_match('/[^\x00-\x7f]/', $string) === 1) {
                    throw new StringPreparationException('Failed to transcode a string that is not ASCII.');
                }
                return $string;
                // UCS-2 to UTF-8
            case Element::TYPE_BMP_STRING:
                return mb_convert_encoding($string, 'UTF-8', 'UCS-2BE');
                // UCS-4 to UTF-8
            case Element::TYPE_UNIVERSAL_STRING:
                return mb_convert_encoding($string, 'UTF-8', 'UCS-4BE');
                // RFC 4518 leaves the mapping of a TeletexString to Unicode a local matter. It is read as ISO 8859-1,
                // as OpenSSL reads it, so that it compares equal to the same text in any other string type. Standing
                // in its encoding in hexadecimal instead made it equal to no other string type, and equal to a
                // UTF8String spelling that hexadecimal.
            case Element::TYPE_T61_STRING:
                return mb_convert_encoding($string, 'UTF-8', 'ISO-8859-1');
        }
        throw new LogicException(sprintf('Unsupported string type %s.', Element::tagToName($this->_type)));
    }
}
