<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\ValidationException;
use App\Core\Validator;
use PHPUnit\Framework\TestCase;

final class ValidatorTest extends TestCase
{
    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $rules
     * @return array<string, list<string>>
     */
    private function errors(array $input, array $rules): array
    {
        try {
            (new Validator())->validate($input, $rules);

            return [];
        } catch (ValidationException $e) {
            return $e->errors;
        }
    }

    public function testRequiredRejectsMissingAndBlank(): void
    {
        $this->assertArrayHasKey('name', $this->errors([], ['name' => 'required']));
        $this->assertArrayHasKey('name', $this->errors(['name' => '   '], ['name' => 'required']));
        $this->assertSame([], $this->errors(['name' => 'x'], ['name' => 'required']));
    }

    public function testReturnsOnlyValidatedTrimmedKeysAndNullsBlanks(): void
    {
        $data = (new Validator())->validate(
            ['name' => '  Tendai  ', 'note' => '', 'extra' => 'dropped'],
            ['name' => 'required|string', 'note' => 'nullable|string'],
        );
        $this->assertSame(['name' => 'Tendai', 'note' => null], $data);
    }

    public function testRawDoesNotTrim(): void
    {
        $data = (new Validator())->validate(['password' => ' pass word '], ['password' => 'required|raw']);
        $this->assertSame(' pass word ', $data['password']);
    }

    public function testMaxAndMinOnStringsCountCharacters(): void
    {
        $this->assertArrayHasKey('p', $this->errors(['p' => str_repeat('a', 29)], ['p' => 'required|min:30']));
        $this->assertSame([], $this->errors(['p' => str_repeat('ü', 30)], ['p' => 'required|min:30|max:30']));
    }

    public function testIntegerBoundsAndCast(): void
    {
        $this->assertArrayHasKey('s', $this->errors(['s' => '6'], ['s' => 'required|integer|between:1,5']));
        $this->assertArrayHasKey('s', $this->errors(['s' => '2.5'], ['s' => 'required|integer']));
        $this->assertSame(['s' => 4], (new Validator())->validate(['s' => '4'], ['s' => 'required|integer|between:1,5']));
    }

    public function testInRule(): void
    {
        $this->assertArrayHasKey('t', $this->errors(['t' => 'castle'], ['t' => 'required|in:residential,commercial']));
        $this->assertSame([], $this->errors(['t' => 'commercial'], ['t' => 'required|in:residential,commercial']));
    }

    public function testDatesAndOrdering(): void
    {
        $rules = ['start_date' => 'required|date', 'end_date' => 'nullable|date|after_or_equal:start_date'];
        $this->assertArrayHasKey('start_date', $this->errors(['start_date' => '2026-02-30'], $rules));
        $this->assertArrayHasKey('end_date', $this->errors(['start_date' => '2026-03-01', 'end_date' => '2026-02-28'], $rules));
        $this->assertSame([], $this->errors(['start_date' => '2026-03-01', 'end_date' => '2026-03-01'], $rules));
        $this->assertSame([], $this->errors(['start_date' => '2026-03-01'], $rules));
    }

    public function testConfirmed(): void
    {
        $rules = ['password' => 'required|raw|confirmed'];
        $this->assertArrayHasKey('password', $this->errors(['password' => 'a1b2c3d4e5', 'password_confirmation' => 'nope'], $rules));
        $this->assertSame([], $this->errors(['password' => 'a1b2c3d4e5', 'password_confirmation' => 'a1b2c3d4e5'], $rules));
    }

    public function testEmailUuidRegexAndBoolean(): void
    {
        $this->assertArrayHasKey('e', $this->errors(['e' => 'not-an-email'], ['e' => 'email']));
        $this->assertArrayHasKey('u', $this->errors(['u' => '1234'], ['u' => 'uuid']));
        $this->assertArrayHasKey('r', $this->errors(['r' => 'abc'], ['r' => 'regex:/^\d+$/']));
        $this->assertSame(['b' => true], (new Validator())->validate(['b' => 'on'], ['b' => 'boolean']));
    }

    public function testArrayRuleAndCount(): void
    {
        $rules = ['scope' => 'required|array|min:1|max:3'];
        $this->assertArrayHasKey('scope', $this->errors(['scope' => 'identity_summary'], $rules));
        $this->assertSame([], $this->errors(['scope' => ['identity_summary', 'current_residence']], $rules));
    }

    public function testUnknownRuleIsAProgrammingError(): void
    {
        $this->expectException(\LogicException::class);
        (new Validator())->validate(['x' => 'y'], ['x' => 'nonsense']);
    }
}
