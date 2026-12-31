<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X501\ASN1\AttributeValue;

use BadMethodCallException;
use function preg_match;
use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Type\Primitive\T61String;
use SpomkyLabs\Pki\ASN1\Type\UnspecifiedType;
use SpomkyLabs\Pki\X501\DN\DNParser;
use SpomkyLabs\Pki\X501\MatchingRule\BinaryMatch;
use SpomkyLabs\Pki\X501\MatchingRule\CaseIgnoreMatch;
use SpomkyLabs\Pki\X501\MatchingRule\MatchingRule;
use SpomkyLabs\Pki\X501\StringPrep\TranscodeStep;

/**
 * Class to hold ASN.1 structure of an unimplemented attribute value.
 */
final class UnknownAttributeValue extends AttributeValue
{
    /**
     * @param Element $_element ASN.1 element.
     */
    protected function __construct(
        string $oid,
        protected Element $_element
    ) {
        parent::__construct($oid);
        $this->oid = $oid;
    }

    public static function create(string $oid, Element $_element): self
    {
        return new self($oid, $_element);
    }

    public function toASN1(): Element
    {
        return $this->_element;
    }

    public function stringValue(): string
    {
        // if value is encoded as a string type
        if ($this->_element->isType(Element::TYPE_STRING)) {
            return $this->_element->asUnspecified()
                ->asString()
                ->string();
        }
        // return DER encoding as a hexstring (see RFC2253 section 2.4)
        return '#' . bin2hex($this->_element->toDER());
    }

    /**
     * RFC 5280 section 7.1 bases the comparison of distinguished names on caseIgnoreMatch and the RFC 4518 string
     * preparation. The attribute types without a value class of their own (domainComponent, dnQualifier, uid,
     * emailAddress, initials, organizationIdentifier, ...) are defined with caseIgnoreMatch or caseIgnoreIA5Match,
     * which prepares the value the same way. Comparing their values octet by octet made a domainComponent written in
     * capitals, or as a BMPString, a different name, and let the octets of one string type stand for another.
     * A value that is not held in a character string the preparation can transcode is compared by its encoding.
     */
    public function equalityMatchingRule(): MatchingRule
    {
        if ($this->_element->isType(Element::TYPE_STRING) && TranscodeStep::isTypeSupported($this->_element->tag())) {
            return CaseIgnoreMatch::create($this->_element->tag());
        }

        return new BinaryMatch();
    }

    /**
     * A string value is escaped (RFC 4514 section 2.4). The string octets of a GeneralString, a GraphicString, a
     * VideotexString, an OCTET STRING or a BIT STRING, among others, need not be UTF-8, which RFC 4514 section 3
     * restricts the string representation to: a value whose octets are not valid UTF-8 is written in the number sign
     * form, the hexadecimal form of its BER encoding, as a value that is not a string. Name::fromString() reads it back
     * to the same encoding (RFC 4514 section 5.2). A value that is valid UTF-8 keeps its escaped form.
     *
     * A TeletexString, whose character set is not settled, is always written in the number sign form, in the primitive
     * or the constructed form it was read in, as DirectoryString writes it for the attribute types that have a value
     * class. Escaping that form instead wrote a string that reads back as a UTF8String.
     */
    public function rfc2253String(): string
    {
        $str = $this->_transcodedString();
        // if value has a string representation
        if ($this->_element->isType(Element::TYPE_STRING)) {
            if ($this->_element->tag() === Element::TYPE_T61_STRING || preg_match('//u', $str) !== 1) {
                return '#' . bin2hex($this->_element->toDER());
            }
            $str = DNParser::escapeString($str);
        }
        return $str;
    }

    public static function fromASN1(UnspecifiedType $el): AttributeValue
    {
        throw new BadMethodCallException('ASN.1 parsing must be implemented in a concrete class.');
    }

    protected function _transcodedString(): string
    {
        // the string form of a TeletexString stays the hexadecimal form of its encoding, as for the known types
        if ($this->_element->tag() === Element::TYPE_T61_STRING) {
            return '#' . bin2hex(T61String::create($this->stringValue())->toDER());
        }
        // if transcoding is defined for the value type
        if (TranscodeStep::isTypeSupported($this->_element->tag())) {
            $step = TranscodeStep::create($this->_element->tag());
            return $step->apply($this->stringValue());
        }
        return $this->stringValue();
    }
}
