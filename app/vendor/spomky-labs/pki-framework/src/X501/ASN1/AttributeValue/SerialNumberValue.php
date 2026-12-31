<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X501\ASN1\AttributeValue;

use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Type\Primitive\UTF8String;
use SpomkyLabs\Pki\ASN1\Type\UnspecifiedType;
use SpomkyLabs\Pki\X501\ASN1\AttributeType;
use SpomkyLabs\Pki\X501\ASN1\AttributeValue\Feature\PrintableStringValue;
use SpomkyLabs\Pki\X501\MatchingRule\CaseIgnoreMatch;
use SpomkyLabs\Pki\X501\MatchingRule\MatchingRule;

/**
 * 'serialNumber' attribute value.
 *
 * X.520 and RFC 5280 (Appendix A.1, X520SerialNumber) give serialNumber the PrintableString syntax, and create()
 * writes one. A primitive UTF8String, which some deployed CAs write instead, is read too and written back as a
 * UTF8String, so that a name read from a certificate re-encodes to the bytes its issuer signed.
 *
 * @see https://www.itu.int/ITU-T/formal-language/itu-t/x/x520/2012/SelectedAttributeTypes.html#SelectedAttributeTypes.serialNumber
 */
final class SerialNumberValue extends PrintableStringValue
{
    /**
     * @param string $value String value
     * @param int $stringTag ASN.1 string type tag
     */
    protected function __construct(
        string $value,
        private readonly int $stringTag = Element::TYPE_PRINTABLE_STRING
    ) {
        parent::__construct(AttributeType::OID_SERIAL_NUMBER, $value);
    }

    public static function create(string $value): self
    {
        return new self($value);
    }

    /**
     * Read a PrintableString, or a primitive UTF8String.
     *
     * Only UTF8String is accepted besides PrintableString: its octets are already UTF-8, so the string forms and the
     * comparison need no transcoding. Any other type is refused, as before.
     */
    public static function fromASN1(UnspecifiedType $el): self
    {
        $element = $el->asElement();
        if ($element instanceof UTF8String) {
            return new self($element->string(), Element::TYPE_UTF8_STRING);
        }
        return self::create($el->asPrintableString()->string());
    }

    /**
     * Write the value back under the string type it was read in.
     */
    public function toASN1(): Element
    {
        if ($this->stringTag === Element::TYPE_UTF8_STRING) {
            return UTF8String::create($this->_string);
        }
        return parent::toASN1();
    }

    /**
     * Prepare the value under its own string type (RFC 4518 section 2.1).
     */
    public function equalityMatchingRule(): MatchingRule
    {
        return CaseIgnoreMatch::create($this->stringTag);
    }
}
