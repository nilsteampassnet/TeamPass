<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X501\ASN1\AttributeValue;

use BadMethodCallException;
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

    public function rfc2253String(): string
    {
        $str = $this->_transcodedString();
        // if value has a string representation
        if ($this->_element->isType(Element::TYPE_STRING)) {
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
