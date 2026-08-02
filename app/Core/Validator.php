<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Minimal rule-string validator: 'required|email|max:255'.
 * Throws a 422 HttpException carrying per-field errors.
 */
final class Validator
{
    private array $errors = [];

    private array $validated = [];

    public function __construct(private readonly array $data)
    {
    }

    public static function make(array $data): self
    {
        return new self($data);
    }

    /** @param array<string,string> $rules field => 'rule|rule:arg' */
    public function validate(array $rules): array
    {
        foreach ($rules as $field => $ruleString) {
            $value    = $this->data[$field] ?? null;
            $ruleList = explode('|', $ruleString);
            $optional = ! in_array('required', $ruleList, true);

            if ($this->isEmpty($value)) {
                if (! $optional) {
                    $this->errors[$field][] = 'This field is required.';
                }
                if (in_array('nullable', $ruleList, true) || $optional) {
                    continue;
                }
                continue;
            }

            foreach ($ruleList as $rule) {
                if ($rule === '' || $rule === 'required' || $rule === 'nullable') {
                    continue;
                }

                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $this->apply($field, $value, (string) $name, $arg, $ruleList);
            }

            if (! isset($this->errors[$field])) {
                $this->validated[$field] = $this->cast($value, $ruleList);
            }
        }

        if ($this->errors !== []) {
            throw HttpException::unprocessable('The given data was invalid.', $this->errors);
        }

        return $this->validated;
    }

    private function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || (is_array($value) && $value === []);
    }

    /** @param list<string> $rules the full rule list for this field */
    private function apply(string $field, mixed $value, string $name, ?string $arg, array $rules = []): void
    {
        $label = str_replace('_', ' ', $field);

        switch ($name) {
            case 'string':
                if (! is_string($value)) {
                    $this->errors[$field][] = 'Must be text.';
                }
                break;

            case 'int':
                if (! is_numeric($value) || (string) (int) $value !== ltrim((string) $value, '+')) {
                    $this->errors[$field][] = 'Must be a whole number.';
                }
                break;

            case 'numeric':
                if (! is_numeric($value)) {
                    $this->errors[$field][] = 'Must be a number.';
                }
                break;

            case 'bool':
                if (filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === null) {
                    $this->errors[$field][] = 'Must be true or false.';
                }
                break;

            case 'email':
                if (! is_string($value) || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
                    $this->errors[$field][] = 'Must be a valid email address.';
                }
                break;

            case 'url':
                if (! is_string($value) || filter_var($value, FILTER_VALIDATE_URL) === false) {
                    $this->errors[$field][] = 'Must be a valid URL.';
                }
                break;

            case 'min':
                if ($this->comparesByValue($value, $rules)) {
                    if ((float) $value < (float) $arg) {
                        $this->errors[$field][] = "Must be at least {$arg}.";
                    }
                } elseif (mb_strlen((string) $value) < (int) $arg) {
                    $this->errors[$field][] = "Must be at least {$arg} characters.";
                }
                break;

            case 'max':
                if ($this->comparesByValue($value, $rules)) {
                    if ((float) $value > (float) $arg) {
                        $this->errors[$field][] = "Must not be greater than {$arg}.";
                    }
                } elseif (mb_strlen((string) $value) > (int) $arg) {
                    $this->errors[$field][] = "Must not exceed {$arg} characters.";
                }
                break;

            case 'in':
                if (! in_array((string) $value, explode(',', (string) $arg), true)) {
                    $this->errors[$field][] = 'Invalid ' . $label . ' selected.';
                }
                break;

            case 'regex':
                if (! is_string($value) || preg_match((string) $arg, $value) !== 1) {
                    $this->errors[$field][] = 'Format is invalid.';
                }
                break;

            case 'date':
                if (strtotime((string) $value) === false) {
                    $this->errors[$field][] = 'Must be a valid date.';
                }
                break;

            case 'array':
                if (! is_array($value)) {
                    $this->errors[$field][] = 'Must be a list.';
                }
                break;

            case 'confirmed':
                if (($this->data[$field . '_confirmation'] ?? null) !== $value) {
                    $this->errors[$field][] = 'Confirmation does not match.';
                }
                break;

            case 'password':
                // Length is the dominant factor; we require a floor plus some variety.
                $string = (string) $value;
                if (mb_strlen($string) < 10) {
                    $this->errors[$field][] = 'Must be at least 10 characters.';
                } elseif (preg_match('/[A-Za-z]/', $string) !== 1 || preg_match('/\d/', $string) !== 1) {
                    $this->errors[$field][] = 'Must contain both letters and numbers.';
                }
                break;
        }
    }

    /**
     * Whether min/max should compare the numeric VALUE or the string LENGTH.
     *
     * The declared type wins over what the content happens to look like: a
     * password of "1234" is a four-character string, not the number one
     * thousand two hundred and thirty-four. Getting this wrong made every
     * all-digit password fail `max:191` with "Must not be greater than 191".
     *
     * @param list<string> $rules
     */
    private function comparesByValue(mixed $value, array $rules): bool
    {
        if (in_array('string', $rules, true)) {
            return false;
        }

        if (in_array('int', $rules, true) || in_array('numeric', $rules, true)) {
            return true;
        }

        // Untyped field: fall back to inspecting the value.
        return is_numeric($value);
    }

    private function cast(mixed $value, array $rules): mixed
    {
        if (in_array('int', $rules, true)) {
            return (int) $value;
        }

        if (in_array('numeric', $rules, true)) {
            return (float) $value;
        }

        if (in_array('bool', $rules, true)) {
            return (bool) filter_var($value, FILTER_VALIDATE_BOOL);
        }

        return is_string($value) ? trim($value) : $value;
    }
}
