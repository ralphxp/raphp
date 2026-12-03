<?php

declare(strict_types=1);

namespace Raphp\Tests\Validation;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Raphp\Http\Form;
use Raphp\Validation\Field;
use Raphp\Validation\Validator;

/**
 * The validator (plan P9.3): each rule passing and failing, conversion of form strings, missing values, nesting,
 * every error at once, your own messages and rules, and the 422 response.
 */
final class ValidatorTest extends TestCase
{
    /** @return iterable<string, array{Field, mixed, mixed}> a field, an input, what comes out */
    public static function passing(): iterable
    {
        yield 'string' => [Field::string(), 'héllo', 'héllo'];
        yield 'trim' => [Field::string()->trim(), "  a b \n", 'a b'];
        yield 'integer from int' => [Field::integer(), 42, 42];
        yield 'integer from form' => [Field::integer(), '-42', -42];
        yield 'integer with plus' => [Field::integer(), '+7', 7];
        yield 'integer largest' => [Field::integer(), (string) PHP_INT_MAX, PHP_INT_MAX];
        yield 'number from int' => [Field::number(), 3, 3.0];
        yield 'number from float' => [Field::number(), 2.5, 2.5];
        yield 'number from form' => [Field::number(), '-1.5e2', -150.0];
        yield 'number like .5' => [Field::number(), '.5', 0.5];
        yield 'boolean true' => [Field::boolean(), true, true];
        yield 'boolean false' => [Field::boolean(), false, false];
        yield 'boolean on' => [Field::boolean(), 'on', true];
        yield 'boolean YES' => [Field::boolean(), 'YES', true];
        yield 'boolean 0' => [Field::boolean(), '0', false];
        yield 'boolean int 1' => [Field::boolean(), 1, true];
        yield 'boolean off' => [Field::boolean(), 'off', false];
        yield 'length min' => [Field::string()->length(min: 2), 'ab', 'ab'];
        yield 'length in characters' => [Field::string()->length(max: 2), 'éé', 'éé'];
        yield 'range' => [Field::integer()->range(min: 1, max: 10), '10', 10];
        yield 'range of a number' => [Field::number()->range(min: 0.5), '0.5', 0.5];
        yield 'pattern' => [Field::string()->pattern('/\A[A-Z]{3}\z/'), 'NGN', 'NGN'];
        yield 'one of' => [Field::string()->oneOf(['red', 'green']), 'green', 'green'];
        yield 'one of after conversion' => [Field::integer()->oneOf([1, 2]), '2', 2];
        yield 'email' => [Field::string()->email(), 'ada@example.org', 'ada@example.org'];
        yield 'url' => [Field::string()->url(), 'https://example.org/a?b=c', 'https://example.org/a?b=c'];
        yield 'url, scheme in capitals' => [Field::string()->url(), 'HTTP://example.org/', 'HTTP://example.org/'];
        yield 'url of another scheme' => [Field::string()->url(['ftp']), 'ftp://example.org/', 'ftp://example.org/'];
        yield 'list' => [Field::list(Field::integer()), ['1', 2], [1, 2]];
        yield 'list length' => [Field::list(Field::string())->length(min: 1, max: 2), ['a', 'b'], ['a', 'b']];
        yield 'empty list' => [Field::list(Field::string()), [], []];
        yield 'list without missing items' => [Field::list(Field::string()), ['a', '', 'b'], ['a', 'b']];
        yield 'object' => [Field::object(['city' => Field::string(), 'zip' => Field::integer()]), ['city' => 'Lagos', 'zip' => '100001', 'extra' => 'x'], ['city' => 'Lagos', 'zip' => 100001]];
        yield 'check' => [Field::integer()->check(static fn(mixed $n): ?string => $n === 4 ? null : 'not four'), '4', 4];
    }

    #[DataProvider('passing')]
    public function testARulePasses(Field $field, mixed $input, mixed $expected): void
    {
        $result = (new Validator(['f' => $field]))->validate(['f' => $input]);

        self::assertSame([], $result->errors());
        self::assertTrue($result->valid());
        self::assertSame(['f' => $expected], $result->values());
    }

    /** @return iterable<string, array{Field, mixed, array<string, list<string>>}> a field, an input, its errors */
    public static function failing(): iterable
    {
        yield 'required, absent' => [Field::string()->required(), null, ['f' => ['is required']]];
        yield 'required, empty' => [Field::string()->required(), '', ['f' => ['is required']]];
        yield 'required, only spaces with trim' => [Field::string()->trim()->required(), '   ', ['f' => ['is required']]];
        yield 'string, not text' => [Field::string(), 42, ['f' => ['must be text']]];
        yield 'string, bad UTF-8' => [Field::string(), "\xC3\x28", ['f' => ['must be text']]];
        yield 'string, an array' => [Field::string(), ['a'], ['f' => ['must be text']]];
        yield 'integer, a word' => [Field::integer(), 'ten', ['f' => ['must be a whole number']]];
        yield 'integer, a fraction' => [Field::integer(), '1.5', ['f' => ['must be a whole number']]];
        yield 'integer, a float' => [Field::integer(), 2.0, ['f' => ['must be a whole number']]];
        yield 'integer, with spaces' => [Field::integer(), ' 12', ['f' => ['must be a whole number']]];
        yield 'integer, too large' => [Field::integer(), '9223372036854775808', ['f' => ['must be a whole number']]];
        yield 'integer, a boolean' => [Field::integer(), true, ['f' => ['must be a whole number']]];
        yield 'number, a word' => [Field::number(), 'NaN', ['f' => ['must be a number']]];
        yield 'number, hex' => [Field::number(), '0x1A', ['f' => ['must be a number']]];
        yield 'number, infinite' => [Field::number(), '1e999', ['f' => ['must be a number']]];
        yield 'number, infinite float' => [Field::number(), INF, ['f' => ['must be a number']]];
        yield 'boolean, maybe' => [Field::boolean(), 'maybe', ['f' => ['must be true or false']]];
        yield 'boolean, 2' => [Field::boolean(), 2, ['f' => ['must be true or false']]];
        yield 'list, an object' => [Field::list(Field::string()), ['a' => 'x'], ['f' => ['must be a list']]];
        yield 'list, a string' => [Field::list(Field::string()), 'x', ['f' => ['must be a list']]];
        yield 'object, a string' => [Field::object([]), 'x', ['f' => ['must be a group of fields']]];
        yield 'length, too short' => [Field::string()->length(min: 3), 'ab', ['f' => ['must be at least 3 characters long']]];
        yield 'length, too long' => [Field::string()->length(max: 2), 'abc', ['f' => ['must be at most 2 characters long']]];
        yield 'list, too few' => [Field::list(Field::string())->length(min: 2), ['a'], ['f' => ['must be at least 2 items long']]];
        yield 'list, too many' => [Field::list(Field::string())->length(max: 1), ['a', 'b'], ['f' => ['must be at most 1 items long']]];
        yield 'range, too small' => [Field::integer()->range(min: 1), '0', ['f' => ['must be at least 1']]];
        yield 'range, too large' => [Field::number()->range(max: 1.5), '1.6', ['f' => ['must be at most 1.5']]];
        yield 'pattern' => [Field::string()->pattern('/\A[A-Z]{3}\z/'), 'NGNX', ['f' => ['is not in the expected form']]];
        yield 'one of' => [Field::string()->oneOf(['red', 'green']), 'blue', ['f' => ["must be one of 'red', 'green'"]]];
        yield 'one of, strictly' => [Field::integer()->oneOf(['1']), '1', ['f' => ["must be one of '1'"]]];
        yield 'email' => [Field::string()->email(), 'ada@', ['f' => ['must be an e-mail address']]];
        yield 'url, no scheme' => [Field::string()->url(), 'example.org', ['f' => ['must be a link starting with http:// or https://']]];
        yield 'url, javascript' => [Field::string()->url(), 'javascript://alert(1)', ['f' => ['must be a link starting with http:// or https://']]];
        yield 'url, scheme not allowed' => [Field::string()->url(['https']), 'http://example.org/', ['f' => ['must be a link starting with https://']]];
        yield 'list item' => [Field::list(Field::integer()->range(max: 5)), ['1', 'x', '9'], ['f.1' => ['must be a whole number'], 'f.2' => ['must be at most 5']]];
        yield 'object field' => [Field::object(['city' => Field::string()->required(), 'zip' => Field::integer()]), ['zip' => 'x'], ['f.city' => ['is required'], 'f.zip' => ['must be a whole number']]];
        yield 'check' => [Field::integer()->check(static fn(mixed $n): ?string => $n === 4 ? null : 'not four'), '5', ['f' => ['not four']]];
        yield 'several rules at once' => [Field::string()->length(min: 5)->pattern('/\A\d+\z/'), 'ab', ['f' => ['must be at least 5 characters long', 'is not in the expected form']]];
    }

    /** @param array<string, list<string>> $errors */
    #[DataProvider('failing')]
    public function testARuleFails(Field $field, mixed $input, array $errors): void
    {
        $result = (new Validator(['f' => $field]))->validate(['f' => $input]);

        self::assertSame($errors, $result->errors());
        self::assertFalse($result->valid());
        self::assertSame([], $result->values(), 'no values from input that is not valid');
    }

    public function testMissingValuesAreLeftOutOrTakeTheirDefaultAndNoOtherRuleRuns(): void
    {
        $result = (new Validator([
            'absent' => Field::string()->length(min: 5)->email(),
            'empty' => Field::integer()->range(min: 1),
            'null' => Field::boolean(),
            'page' => Field::integer()->default(1)->range(min: 5),
            'agree' => Field::boolean()->default(false),
        ]))->validate(['empty' => '', 'null' => null, 'unknown' => 'dropped']);

        self::assertSame([], $result->errors());
        self::assertSame(['page' => 1, 'agree' => false], $result->values(), 'a default is used as it is, unchecked');
    }

    public function testEveryErrorOfEveryFieldAtOnce(): void
    {
        $result = (new Validator([
            'name' => Field::string()->required(),
            'email' => Field::string()->required()->email(),
            'age' => Field::integer()->range(min: 18),
            'tags' => Field::list(Field::string()->length(max: 3)),
        ]))->validate(['email' => 'nope', 'age' => '12', 'tags' => ['ok', 'too long']]);

        self::assertSame([
            'name' => ['is required'],
            'email' => ['must be an e-mail address'],
            'age' => ['must be at least 18'],
            'tags.1' => ['must be at most 3 characters long'],
        ], $result->errors());
        self::assertSame('is required', $result->error('name'));
        self::assertNull($result->error('missing'));
    }

    public function testYourOwnMessagesAndRules(): void
    {
        $field = Field::string()->required()->length(min: 3, max: 5)->email()
            ->messages(['required' => 'Tell us your e-mail', 'length.min' => 'At least {min}, please', 'length.max' => 'No more than {max}', 'email' => 'That is not an address']);
        $validator = new Validator(['e' => $field, 'n' => Field::integer()->range(min: 1, max: 9)->messages(['range.min' => '{min} or more', 'range.max' => '{max} or less', 'type' => 'A number, please']), 'c' => Field::string()->oneOf(['a'])->messages(['oneOf' => 'Only {values}'])]);

        self::assertSame(['e' => ['Tell us your e-mail']], $validator->validate([])->errors());
        self::assertSame(['e' => ['At least 3, please', 'That is not an address']], $validator->validate(['e' => 'ab'])->errors());
        self::assertSame(['e' => ['No more than 5', 'That is not an address']], $validator->validate(['e' => 'abcdef'])->errors());
        self::assertSame(['e' => ['Tell us your e-mail'], 'n' => ['A number, please'], 'c' => ["Only 'a'"]], $validator->validate(['n' => 'x', 'c' => 'b'])->errors());
        self::assertSame(['n' => ['1 or more']], $validator->validate(['e' => 'a@b.c', 'n' => '0'])->errors());
        self::assertSame(['n' => ['9 or less']], $validator->validate(['e' => 'a@b.c', 'n' => '10'])->errors());
        self::assertSame(['u' => ['https only']], (new Validator(['u' => Field::string()->url()->messages(['url' => 'https only'])]))->validate(['u' => 'x'])->errors());
        self::assertSame(['p' => ['bad code']], (new Validator(['p' => Field::string()->pattern('/\A\d\z/')->messages(['pattern' => 'bad code'])]))->validate(['p' => 'x'])->errors());
    }

    public function testYourRulesSeeOnlyValuesThatPassedTheOthersAndRunInOrder(): void
    {
        $seen = [];
        $field = Field::list(Field::integer())
            ->check(static function (mixed $value) use (&$seen): ?string {
                $seen[] = $value;

                return null;
            })
            ->check(static fn(mixed $value): ?string => is_array($value) && array_sum($value) > 10 ? 'adds up to more than 10' : null);
        $validator = new Validator(['f' => $field]);

        self::assertSame(['f.1' => ['must be a whole number']], $validator->validate(['f' => ['1', 'x']])->errors());
        self::assertSame([], $seen, 'not called with a list that has a bad item');
        self::assertSame(['f' => ['adds up to more than 10']], $validator->validate(['f' => ['5', '6']])->errors());
        self::assertSame([[5, 6]], $seen, 'called with the converted list');
    }

    public function testAFormGoesInThroughToArray(): void
    {
        $form = new Form(['name' => ['Ada'], 'age' => ['36'], 'langs[]' => ['php', 'rust'], 'address[city]' => ['Lagos'], 'newsletter' => ['on']]);
        $result = (new Validator([
            'name' => Field::string()->required(),
            'age' => Field::integer(),
            'langs' => Field::list(Field::string()),
            'address' => Field::object(['city' => Field::string()]),
            'newsletter' => Field::boolean()->default(false),
            'terms' => Field::boolean()->default(false),
        ]))->validate($form->toArray());

        self::assertSame(['name' => 'Ada', 'age' => 36, 'langs' => ['php', 'rust'], 'address' => ['city' => 'Lagos'], 'newsletter' => true, 'terms' => false], $result->values());
    }

    public function testInputThatIsNotAnArrayFailsAsAWhole(): void
    {
        $result = (new Validator(['a' => Field::string()]))->validate('just text');

        self::assertSame(['' => ['must be a group of fields']], $result->errors());
    }

    public function testTheResponseIs422WithTheErrorsAsJson(): void
    {
        $response = (new Validator(['email' => Field::string()->required(), 'name' => Field::string()->length(min: 2)]))->validate(['name' => 'é'])->response();

        self::assertSame(422, $response->getStatus());
        self::assertSame('application/json; charset=utf-8', $response->getHeader('content-type'));
        self::assertSame('{"errors":{"email":["is required"],"name":["must be at least 2 characters long"]}}' . "\n", \Amp\ByteStream\buffer($response->getBody()));
    }

    public function testRulesThatCannotWorkAreRefusedWhenMade(): void
    {
        foreach ([
            [static fn() => Field::string()->length(min: -1), 'a length goes from 0 up'],
            [static fn() => Field::string()->length(max: -1), 'a length goes from 0 up'],
            [static fn() => Field::string()->length(min: 3, max: 2), 'a length goes from 0 up'],
            [static fn() => Field::integer()->range(min: 3, max: 2), "a range's min (3) is larger than its max (2)"],
            [static fn() => Field::string()->pattern('/unclosed'), 'not a valid regular expression: /unclosed'],
        ] as [$make, $message]) {
            try {
                $make();
                self::fail("accepted: {$message}");
            } catch (InvalidArgumentException $error) {
                self::assertStringStartsWith($message, $error->getMessage());
            }
        }
        self::assertInstanceOf(Field::class, Field::string()->length(min: 2, max: 2));
        self::assertInstanceOf(Field::class, Field::integer()->range(min: 2, max: 2));
    }

    public function testAFieldIsNotChangedByAddingARule(): void
    {
        $base = Field::string();
        $required = $base->required();

        self::assertSame([], (new Validator(['a' => $base]))->validate([])->errors());
        self::assertSame(['a' => ['is required']], (new Validator(['a' => $required]))->validate([])->errors());
    }
}
