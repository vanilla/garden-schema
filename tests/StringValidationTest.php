<?php
/**
 * @author Todd Burry <todd@vanillaforums.com>
 * @copyright 2009-2018 Vanilla Forums Inc.
 * @license MIT
 */

namespace Garden\Schema\Tests;

use DateTime;
use Garden\Schema\Schema;
use Garden\Schema\Tests\Fixtures\TestEnum;
use Garden\Schema\Validation;
use Garden\Schema\ValidationException;

/**
 * Test string validation properties.
 */
class StringValidationTest extends AbstractSchemaTest {
    /**
     * Test string min length constraints.
     *
     * @param string $str The string to test.
     * @param string $code The expected error code, if any.
     * @param int $minLength The min length to test.
     * @param int $flags Flags to set on the schema.
     *
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideMinLengthTests')]
    public function testMinLength($str, $code, $minLength = 3, ?int $flags = null) {
        $schema = Schema::parse(['str:s' => ['minLength' => $minLength]]);
        if ($flags) {
            $schema->setFlags($flags);
        }

        try {
            $schema->validate(['str' => $str]);

            if (!empty($code)) {
                $this->fail("'$str' shouldn't validate against a min length of $minLength.");
            } else {
                // Everything validated correctly.
                $this->assertTrue(true);
            }
        } catch (ValidationException $ex) {
            $this->assertFieldHasError($ex->getValidation(), 'str', $code);
        }
    }

    /**
     * Provide test data for {@link testMinLength()}.
     *
     * @return array Returns a data provider array.
     */
    public static function provideMinLengthTests() {
        $r = [
            'empty' => ['', 'required'],  // Empty string on required field now shows "required" error
            'ab' => ['ab', 'minLength'],
            'abc' => ['abc', ''],
            'abcd' => ['abcd', ''],
            'empty 1' => ['', 'required', 1],  // Empty string with minLength=1 now shows "required" error
            'empty 0' => ['', '', 0],
            'unicode as bytes success' => ['😱', 'minLength', 4],
            'unicode as unicode fail' => ['😱', 'minLength', 2, Schema::VALIDATE_STRING_LENGTH_AS_UNICODE],
            'unicode as unicode success' => ['😱', '', 1, Schema::VALIDATE_STRING_LENGTH_AS_UNICODE],

        ];

        return $r;
    }

    /**
     * Test string max length constraints.
     *
     * @param string $str The string to test.
     * @param string $code The expected error code, if any.
     * @param int $maxLength The max length to test.
     *
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideMaxLengthTests')]
    public function testMaxLength($str, string $code = '', int $maxLength = 3) {
        $schema = Schema::parse(['str:s?' => [
            'maxLength' => $maxLength,
        ]]);

        try {
            $schema->validate(['str' => $str]);

            if (!empty($code)) {
                $this->fail("'$str' shouldn't validate against a max length of $maxLength.");
            } else {
                // Everything validated correctly.
                $this->assertTrue(true);
            }
        } catch (ValidationException $ex) {
            $this->assertFieldHasError($ex->getValidation(), 'str', $code);
        }
    }

    /**
     * Provide test data for {@link testMaxLength()}.
     *
     * @return array Returns a data provider array.
     */
    public static function provideMaxLengthTests() {
        $r = [
            'empty' => [''],
            'ab' => ['ab'],
            'abc' => ['abc'],
            'abcd' => ['abcd', 'maxLength'],
        ];

        return $r;
    }

    /**
     * Test byte length validation.
     *
     * @param array $value
     * @param string|array|null $exceptionMessages Null, an expected exception message, or multiple expected exception messages.
     * @param bool $forceByteLength Set this to true to force all maxLengths to be byte length.
     *
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideByteLengths')]
    public function testByteLengthValidation(array $value, $exceptionMessages = null, bool $forceByteLength = false) {
        $schema = Schema::parse([
            'justLength:s?' => [
                'maxLength' => 4,
            ],
            'justByteLength:s?' => [
                'maxByteLength' => 8,
            ],
            'mixedLengths:s?' => [
                'maxLength' => 4,
                'maxByteLength' => 6
            ],
        ]);
        if ($forceByteLength) {
            $schema->setFlag(Schema::VALIDATE_STRING_LENGTH_AS_UNICODE, false);
        }

        try {
            $schema->validate($value);
            // We were expecting success.
            $this->assertTrue(true);
        } catch (ValidationException $e) {
            if ($exceptionMessages !== null) {
                $actual = $e->getMessage();
                $exceptionMessages = is_array($exceptionMessages) ? $exceptionMessages : [$exceptionMessages];
                foreach ($exceptionMessages as $expected) {
                    $this->assertStringContainsString($expected, $actual);
                }
            } else {
                throw $e;
            }
        }
    }

    /**
     * @return array
     */
    public static function provideByteLengths() {
        return [
            'maxLength - short' => [['justLength' => '😱']],
            'maxLength - equal' => [['justLength' => '😱😱😱😱']],
            'maxLength - long' => [['justLength' => '😱😱😱😱😱'], '1 character too long'],
            'byteLength - short' => [['justByteLength' => '😱']],
            'byteLength - equal' => [['justByteLength' => '😱😱']],
            'byteLength - long' => [['justByteLength' => '😱😱a'], '1 byte too long'],
            'mixedLengths - short' => [['mixedLengths' => '😱']],
            'mixedLengths - equal' => [['mixedLengths' => '😱aa']],
            'mixedLengths - long bytes' => [['mixedLengths' => '😱😱'], '2 bytes too long'],
            'mixedLengths - long chars' => [['mixedLengths' => 'aaaaa'], '1 character too long'],
            'mixedLengths - long chars - long bytes' => [['mixedLengths' => '😱😱😱😱😱'], ["1 character too long", "14 bytes too long."]],
            'byteLength flag - short' => [['justLength' => '😱'], null, true],
            'byteLength flag - long' => [['justLength' => '😱😱😱😱'], '12 bytes too long', true],
            'byteLength property is preferred over byte length flag' => [['mixedLengths' => '😱😱'], '2 bytes too long', true]
        ];
    }

    /**
     * Test string pattern constraints.
     *
     * @param string $str The string to test.
     * @param string $code The expected error code, if any.
     * @param string $pattern The pattern to test.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('providePatternTests')]
    public function testPattern($str, $code = '', $pattern = '^[a-z]o+$') {
        $schema = Schema::parse(['str:s?' => ['pattern' => $pattern]]);

        try {
            $schema->validate(['str' => $str]);

            if (!empty($code)) {
                $this->fail("'$str' shouldn't validate against a pattern of $pattern.");
            } else {
                $this->assertMatchesRegularExpression("/{$pattern}/", $str);
            }
        } catch (ValidationException $ex) {
            $this->assertFieldHasError($ex->getValidation(), 'str', $code);
        }
    }

    /**
     * Provide test data for {@link testPattern()}.
     *
     * @return array Returns a data provider array.
     */
    public static function providePatternTests() {
        $r = [
            'empty' => ['', 'pattern'],
            'fo' => ['fo', ''],
            'foo' => ['foooooooooo', ''],
            'abcd' => ['abcd', 'pattern'],
        ];

        return $r;
    }

    /**
     * Test the enum constraint.
     */
    public function testEnum() {
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("value must be one of: one, two, three, null.");
        $this->expectExceptionCode(400);
        $enum = ['one', 'two', 'three', null];
        $schema = Schema::parse([':s|n' => ['enum' => $enum]]);

        foreach ($enum as $str) {
            $this->assertTrue($schema->isValid($str));
        }

        $schema->validate('four');
    }

    /**
     * Test the enum constraint with a backed enum class.
     */
    public function testEnumClassValidValues(): void {
        // Test with super shorthand
        $schema = Schema::parse(['val' => TestEnum::class]);
        $this->assertEquals(["val" => TestEnum::One], $schema->validate(["val" => 'one']));
        
        // Test with explicit values.
        $schema = Schema::parse([':s' => ['enumClassName' => TestEnum::class]]);
        $this->assertEquals(TestEnum::One, $schema->validate('one'));
        $this->assertEquals(TestEnum::Two, $schema->validate('two'));
        $this->assertEquals(TestEnum::Three, $schema->validate('three'));
        $this->assertEquals(TestEnum::Three, $schema->validate(TestEnum::Three));
        
        // Test with constructed instead of parsed
        $schema = new Schema(['type' => 'string', 'enumClassName' => TestEnum::class]);
        $this->assertEquals(TestEnum::One, $schema->validate('one'));
        
        // Try with a nullable value
        $schema = Schema::parse([':s|n' => ['enumClassName' => TestEnum::class]]);
        $this->assertEquals(TestEnum::One, $schema->validate('one'));
        $this->assertEquals(TestEnum::Two, $schema->validate('two'));
        $this->assertEquals(TestEnum::Three, $schema->validate('three'));
        $this->assertNull($schema->validate(null));

        // Test an invalid value
        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage("value must be one of: one, two, three.");
        $this->expectExceptionCode(400);
        $schema->validate('four');
    }

    /**
     * Test a required empty string with a min length of 0.
     */
    public function testRequiredEmptyString() {
        $schema = Schema::parse([
            'col:s' => ['minLength' => 0]
        ]);

        $emptyData = ['col' => ''];
        $valid = $schema->validate($emptyData);
        $this->assertEmpty($valid['col']);
        $this->assertIsString($valid['col']);

        $nullData = ['col' => null];
        $isValid = $schema->isValid($nullData);
        $this->assertFalse($isValid);

        $missingData = [];
        $isValid = $schema->isValid($missingData);
        $this->assertFalse($isValid);
    }

    /**
     * Test that verifies that optional date-time field accepts empty string("") as a valid value.
     */
    public function testEmptyOptionalDateTime() {
        $schema = Schema::parse([
            'field?' => [
                'type' => 'string',
                'format' => 'date-time',
                'allowNull' => true
            ]
        ]);
        $value['field'] = '';
        $validation = $schema->validate($value);
        $this->assertEquals(['field' => ''], $validation);
    }

    /**
     * Test different date/time parsing.
     *
     * @param mixed $value The value to parse.
     * @param string $expected The expected datetime.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideDateTimeFormatTests')]
    public function testDateTimeFormat($value, $expected) {
        $schema = Schema::parse([':s' => ['format' => 'date-time']]);

        $valid = $schema->validate($value);
        $this->assertEquals($expected, $valid);
    }

    /**
     * Provide date strings in various formats.
     *
     * @return array Returns a data provider array.
     */
    public static function provideDateTimeFormatTests() {
        $dt = new \DateTimeImmutable('1:23pm');

        $r = [
            $dt->format(DateTime::ATOM),
            $dt->format(DateTime::COOKIE),
            $dt->format(DateTime::RFC822),
            $dt->format(DateTime::RFC850),
            $dt->format(DateTime::RFC850),
            $dt->format(DateTime::W3C),
        ];

        $r = array_map(function ($v) use ($dt) {
            return [$v, $dt];
        }, $r);
        $r = array_column($r, null, 0);
        return $r;
    }

    /**
     * Test the email string format.
     */
    public function testEmailFormat() {
        $schema = Schema::parse([':s' => ['format' => 'email']]);

        $this->assertTrue($schema->isValid('todd@example.com'));
        $this->assertTrue($schema->isValid('todd+foo@example.com'));
        $this->assertFalse($schema->isValid('todd@example'));
    }

    /**
     * Test the IPv4 format.
     */
    public function testIPv4Format() {
        $schema = Schema::parse([':s' => ['format' => 'ipv4']]);

        $this->assertTrue($schema->isValid('127.0.0.1'));
        $this->assertTrue($schema->isValid('192.168.5.5'));
        $this->assertFalse($schema->isValid('todd@example'));
    }

    /**
     * Test the IPv6 format.
     */
    public function testIPv6Format() {
        $schema = Schema::parse([':s' => ['format' => 'ipv6']]);

        $this->assertTrue($schema->isValid('2001:0db8:0a0b:12f0:0000:0000:0000:0001'));
        $this->assertTrue($schema->isValid('2001:db8::1'));
        $this->assertFalse($schema->isValid('127.0.0.1'));
    }

    /**
     * Test the IPv6 format.
     */
    public function testIPFormat() {
        $schema = Schema::parse([':s' => ['format' => 'ip']]);

        $this->assertTrue($schema->isValid('2001:0db8:0a0b:12f0:0000:0000:0000:0001'));
        $this->assertTrue($schema->isValid('2001:db8::1'));
        $this->assertTrue($schema->isValid('127.0.0.1'));
        $this->assertFalse($schema->isValid('todd@example'));
    }

    /**
     * Test the IPv6 format.
     *
     * @param string $uri A URI.
     * @param bool $valid Whether the URI should be valid or invalid.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provideUris')]
    public function testUriFormat($uri, $valid = true) {
        $schema = Schema::parse([':s' => ['format' => 'uri']]);

        if ($valid) {
            $this->assertTrue($schema->isValid($uri));
        } else {
            $this->assertFalse($schema->isValid($uri));
        }
    }

    /**
     * Provide test data for {@link testUriFormat()}.
     *
     * @return array Returns a data provider.
     */
    public static function provideUris() {
        $r = [
            ['ftp://ftp.is.co.za/rfc/rfc1808.txt1'],
            ['http://www.ietf.org/rfc/rfc2396.txt'],
            ['ldap://[2001:db8::7]/c=GB?objectClass?one'],
            ['mailto:John.Doe@example.com'],
            ['news:comp.infosystems.www.servers.unix'],
            ['telnet://192.0.2.16:80/'],
            ['aaa', false]
        ];

        return array_column($r, null, 0);
    }
}
