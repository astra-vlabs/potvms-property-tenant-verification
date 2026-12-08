<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Server-side input validation with pipe-delimited rule sets.
 *
 *   $data = $validator->validate($request->all(), [
 *       'start_date' => 'required|date',
 *       'end_date'   => 'nullable|date|after_or_equal:start_date',
 *       'type'       => 'required|in:residential,commercial',
 *   ]);
 *
 * Supported rules: required, nullable, string, integer, numeric, boolean, email, uuid,
 * date, min:n, max:n (length for strings, value for integer/numeric), between:a,b,
 * in:a,b,c, regex:/pattern/, same:field, different:field, after_or_equal:field_or_date,
 * before_or_equal:field_or_date, digits_between:a,b, confirmed, accepted, array,
 * raw (do not trim — use for passwords).
 *
 * Returns only the validated keys; strings are trimmed (unless `raw`) and empty strings become null.
 */
final class Validator
{
    /**
     * @param array<string, mixed> $input
     * @param array<string, string|list<string>> $rules
     * @param array<string, string> $labels human names for fields in messages
     * @return array<string, mixed>
     * @throws ValidationException
     */
    public function validate(array $input, array $rules, array $labels = [], ?string $redirectTo = null): array
    {
        $errors = [];
        $validated = [];

        foreach ($rules as $field => $ruleSet) {
            $ruleList = is_array($ruleSet) ? $ruleSet : explode('|', $ruleSet);
            $value = $input[$field] ?? null;
            if (is_string($value) && !in_array('raw', $ruleList, true)) {
                $value = trim($value);
                if ($value === '') {
                    $value = null;
                }
            }
            $label = $labels[$field] ?? str_replace('_', ' ', $field);
            $isNumeric = in_array('integer', $ruleList, true) || in_array('numeric', $ruleList, true);

            if ($value === null || $value === []) {
                if (in_array('required', $ruleList, true)) {
                    $errors[$field][] = ucfirst($label) . ' is required.';
                } elseif (in_array('accepted', $ruleList, true)) {
                    $errors[$field][] = ucfirst($label) . ' must be accepted.';
                }
                $validated[$field] = null;
                continue;
            }

            foreach ($ruleList as $rule) {
                [$name, $param] = array_pad(explode(':', $rule, 2), 2, null);
                $message = $this->check($name, $param, $value, $input, $field, $label, $isNumeric);
                if ($message !== null) {
                    $errors[$field][] = $message;
                    break;
                }
            }

            $validated[$field] = $this->cast($value, $ruleList);
        }

        if ($errors !== []) {
            throw new ValidationException($errors, $redirectTo);
        }

        return $validated;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function check(
        string $rule,
        ?string $param,
        mixed $value,
        array $input,
        string $field,
        string $label,
        bool $isNumeric,
    ): ?string {
        $l = ucfirst($label);
        $str = is_scalar($value) ? (string) $value : '';

        return match ($rule) {
            'required', 'nullable', 'raw' => null,
            'string' => is_string($value) ? null : "{$l} must be text.",
            'array' => is_array($value) ? null : "{$l} must be a list.",
            'integer' => filter_var($value, FILTER_VALIDATE_INT) !== false ? null : "{$l} must be a whole number.",
            'numeric' => is_numeric($value) ? null : "{$l} must be a number.",
            'boolean' => in_array($value, [true, false, 0, 1, '0', '1', 'on', 'off', 'yes', 'no'], true)
                ? null : "{$l} must be yes or no.",
            'accepted' => in_array($value, [true, 1, '1', 'on', 'yes'], true) ? null : "{$l} must be accepted.",
            'email' => filter_var($str, FILTER_VALIDATE_EMAIL) !== false ? null : "{$l} must be a valid email address.",
            'uuid' => Uuid::isValid($str) ? null : "{$l} is not a valid reference.",
            'date' => self::parseDate($str) !== null ? null : "{$l} must be a valid date (YYYY-MM-DD).",
            'min' => $this->compareSize($value, (float) $param, $isNumeric, '>=')
                ? null : ($isNumeric ? "{$l} must be at least {$param}." : "{$l} must be at least {$param} characters."),
            'max' => $this->compareSize($value, (float) $param, $isNumeric, '<=')
                ? null : ($isNumeric ? "{$l} must not be greater than {$param}." : "{$l} must not exceed {$param} characters."),
            'between' => $this->between($value, (string) $param, $isNumeric)
                ? null : "{$l} must be between " . str_replace(',', ' and ', (string) $param) . '.',
            'digits_between' => $this->digitsBetween($str, (string) $param)
                ? null : "{$l} must have between " . str_replace(',', ' and ', (string) $param) . ' digits.',
            'in' => in_array($str, explode(',', (string) $param), true) ? null : "{$l} has an invalid value.",
            'regex' => preg_match((string) $param, $str) === 1 ? null : "{$l} has an invalid format.",
            'same' => $str === (string) ($input[(string) $param] ?? '') ? null : "{$l} does not match.",
            'confirmed' => ($input[$field . '_confirmation'] ?? null) === $value
                ? null : "{$l} confirmation does not match.",
            'different' => $str !== (string) ($input[(string) $param] ?? '') ? null : "{$l} must be different.",
            'after_or_equal' => $this->compareDate($str, (string) $param, $input, '>=')
                ? null : "{$l} must not be before " . str_replace('_', ' ', (string) $param) . '.',
            'before_or_equal' => $this->compareDate($str, (string) $param, $input, '<=')
                ? null : "{$l} must not be after " . str_replace('_', ' ', (string) $param) . '.',
            default => throw new \LogicException("Unknown validation rule: {$rule}"),
        };
    }

    private function compareSize(mixed $value, float $limit, bool $isNumeric, string $op): bool
    {
        if (is_array($value)) {
            $size = count($value);
        } elseif ($isNumeric) {
            if (!is_numeric($value)) {
                return false;
            }
            $size = (float) $value;
        } else {
            $size = mb_strlen((string) $value);
        }

        return $op === '>=' ? $size >= $limit : $size <= $limit;
    }

    private function between(mixed $value, string $param, bool $isNumeric): bool
    {
        [$min, $max] = array_map('floatval', array_pad(explode(',', $param), 2, '0'));

        return $this->compareSize($value, $min, $isNumeric, '>=') && $this->compareSize($value, $max, $isNumeric, '<=');
    }

    private function digitsBetween(string $value, string $param): bool
    {
        [$min, $max] = array_map('intval', array_pad(explode(',', $param), 2, '0'));

        return ctype_digit($value) && strlen($value) >= $min && strlen($value) <= $max;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function compareDate(string $value, string $other, array $input, string $op): bool
    {
        $date = self::parseDate($value);
        if ($date === null) {
            return false;
        }
        $otherValue = array_key_exists($other, $input) ? (string) $input[$other] : $other;
        if ($otherValue === '' || $otherValue === 'null') {
            return true;
        }
        $otherDate = $otherValue === 'today' ? new \DateTimeImmutable('today') : self::parseDate($otherValue);
        if ($otherDate === null) {
            return true; // the other field has its own error
        }

        return $op === '>=' ? $date >= $otherDate : $date <= $otherDate;
    }

    /**
     * Parse a strict Y-m-d date.
     */
    public static function parseDate(string $value): ?\DateTimeImmutable
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            return null;
        }

        return $date;
    }

    /**
     * @param list<string> $rules
     */
    private function cast(mixed $value, array $rules): mixed
    {
        if (in_array('integer', $rules, true)) {
            return (int) $value;
        }
        if (in_array('boolean', $rules, true) || in_array('accepted', $rules, true)) {
            return in_array($value, [true, 1, '1', 'on', 'yes'], true);
        }

        return $value;
    }
}
