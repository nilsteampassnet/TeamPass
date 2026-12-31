<?php

declare(strict_types=1);

namespace SpomkyLabs\Pki\X501\ASN1\AttributeValue\Feature;

use function preg_match;
use SpomkyLabs\Pki\ASN1\Component\Identifier;
use SpomkyLabs\Pki\ASN1\Component\Length;
use SpomkyLabs\Pki\ASN1\Element;
use SpomkyLabs\Pki\ASN1\Type\Primitive\PrintableString;
use SpomkyLabs\Pki\X501\ASN1\AttributeValue\AttributeValue;
use SpomkyLabs\Pki\X501\DN\DNParser;
use SpomkyLabs\Pki\X501\MatchingRule\CaseIgnoreMatch;
use SpomkyLabs\Pki\X501\MatchingRule\MatchingRule;
use function strlen;

/**
 * Base class for attribute values having *PrintableString* syntax.
 */
abstract class PrintableStringValue extends AttributeValue
{
    /**
     * @param string $_string String value
     */
    protected function __construct(
        string $oid,
        protected string $_string
    ) {
        parent::__construct($oid);
    }

    public function toASN1(): Element
    {
        return PrintableString::create($this->_string);
    }

    public function stringValue(): string
    {
        return $this->_string;
    }

    public function equalityMatchingRule(): MatchingRule
    {
        // default to caseIgnoreMatch
        return CaseIgnoreMatch::create(Element::TYPE_PRINTABLE_STRING);
    }

    /**
     * The value is escaped (RFC 4514 section 2.4). A value built with create() from octets that are not valid UTF-8,
     * which RFC 4514 section 3 restricts the string representation to, cannot be a PrintableString and has no encoding,
     * toASN1() refusing it: it is written in the number sign form of its octets as the PrintableString create() writes,
     * so that it is not written as an empty value.
     */
    public function rfc2253String(): string
    {
        $str = $this->_transcodedString();
        if (preg_match('//u', $str) !== 1) {
            return '#' . bin2hex(
                Identifier::create(Identifier::CLASS_UNIVERSAL, Identifier::PRIMITIVE, Element::TYPE_PRINTABLE_STRING)
                    ->toDER()
                . Length::create(strlen($this->_string))->toDER()
                . $this->_string
            );
        }
        return DNParser::escapeString($str);
    }

    protected function _transcodedString(): string
    {
        // PrintableString maps directly to UTF-8
        return $this->_string;
    }
}
