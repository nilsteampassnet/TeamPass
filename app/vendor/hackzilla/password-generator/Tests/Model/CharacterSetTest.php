<?php

namespace Hackzilla\PasswordGenerator\Tests\Model;

use Hackzilla\PasswordGenerator\Model\CharacterSet;

class CharacterSetTest extends \PHPUnit\Framework\TestCase
{
    /**
     * @dataProvider characterProvider
     *
     * @param $characters
     * @param $result
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('characterProvider')]
    public function testConstruct($characters, $result): void
    {
        $characterSet = new CharacterSet($characters);

        $this->assertSame($result, $characterSet->getCharacters());
    }

    public static function characterProvider()
    {
        return array(
            array('ABC', 'ABC'),
            array('', ''),
        );
    }

    /**
     * @dataProvider castCharacterProvider
     *
     * @param $characters
     * @param $result
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('castCharacterProvider')]
    public function testConstructCast($characters, $result): void
    {
        $characterSet = new CharacterSet($characters);

        $this->assertSame($result, $characterSet->__toString());
        $this->assertSame($result, (string) $characterSet);
    }

    public static function castCharacterProvider()
    {
        return array(
            array('ABC', 'ABC'),
            array('', ''),
        );
    }
}
