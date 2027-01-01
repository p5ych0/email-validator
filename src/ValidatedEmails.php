<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use Illuminate\Validation\Validator;
use InvalidArgumentException;
use WeakMap;

/** @internal Keep each FormRequest's results isolated, including in long-lived workers. */
final class ValidatedEmails
{
    /** @var WeakMap<Validator, array<string|int, array{ValidationResult, bool}>> */
    private WeakMap $fields;

    public function __construct()
    {
        $this->fields = new WeakMap();
    }

    public function track(#[\SensitiveParameter] Validator $validator, callable $onValidated): void
    {
        if (isset($this->fields[$validator])) {
            return;
        }
        $this->fields[$validator] = [];
        $validator->after(function (#[\SensitiveParameter] Validator $validator) use ($onValidated): void {
            $fields = $this->fields[$validator];
            $this->fields[$validator] = [];
            if ($fields === []) {
                $onValidated([]);

                return;
            }

            // Use Laravel's public rule names to preserve escaped dots as literal path segments.
            $rules = $validator->getRules();
            $names = method_exists($validator, 'getRulesWithoutPlaceholders')
                ? $validator->getRulesWithoutPlaceholders()
                : $rules;
            $failed = $validator->errors()->isNotEmpty();
            $data = $failed ? [] : $validator->validated();
            $results = [];
            foreach (array_combine(array_keys($rules), array_keys($names)) as $attribute => $name) {
                if (!isset($fields[$attribute])) {
                    continue;
                }
                [$result, $object] = $fields[$attribute];
                if ($failed) {
                    // Failed requests expose rejected results only, never typed values.
                    if (!$result->isValid()) {
                        $results[$name] = [$result, false, []];
                    }
                    continue;
                }
                $path = str_replace('\.', '.', preg_split('/(?<!\\\\)\./', (string) $name));
                if ($result->email() !== null && data_get($data, $path) === $result->email()->original()) {
                    $results[$name] = [$result, $object, $path];
                }
            }

            $onValidated($results);
        });
    }

    public function validate(
        #[\SensitiveParameter] Validator $validator,
        string|int $attribute,
        #[\SensitiveParameter] mixed $value,
        array $parameters,
        EmailValidator $service,
        mixed $defaultType,
    ): ValidationResult {
        $type = null;
        $checks = [];
        foreach ($parameters as $parameter) {
            if (!is_string($parameter)) {
                throw new InvalidArgumentException('Expected a safe_email check or return type.');
            }
            $name = strtolower(trim($parameter));
            if ($name !== 'string' && $name !== 'object') {
                $checks[] = $name;
                continue;
            }
            if ($type !== null) {
                throw new InvalidArgumentException('Specify only one safe_email return type.');
            }
            $type = $name;
        }

        $type ??= $defaultType;
        if (!in_array($type, ['object', 'string'], true)) {
            throw new InvalidArgumentException('Set return_type to string or object.');
        }

        // A type modifier alone must preserve every configured check.
        $checks = $checks === [] ? null : $checks;
        $result = is_string($value)
            ? $service->check($value, $checks)
            : ValidationResult::rejected(ValidationResult::INVALID_ADDRESS);

        if (isset($this->fields[$validator])) {
            // Multiple safe_email rules can target one field. Keep Laravel's last failure.
            $previous = $this->fields[$validator][$attribute][0] ?? null;
            if (!$result->isValid() || $previous?->reason() === null) {
                $this->fields[$validator][$attribute] = [$result, $type === 'object'];
            }
        }

        return $result;
    }
}
