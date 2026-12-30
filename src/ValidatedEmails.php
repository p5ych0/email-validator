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

    public function track(Validator $validator, callable $onValidated): void
    {
        if (isset($this->fields[$validator])) {
            return;
        }
        $this->fields[$validator] = [];
        $validator->after(function (Validator $validator) use ($onValidated): void {
            $fields = $this->fields[$validator];
            $this->fields[$validator] = [];
            if ($validator->errors()->isNotEmpty() || $fields === []) {
                $onValidated([]);

                return;
            }

            // Use Laravel's public rule names to preserve escaped dots as literal path segments.
            $rules = $validator->getRules();
            $names = method_exists($validator, 'getRulesWithoutPlaceholders')
                ? $validator->getRulesWithoutPlaceholders()
                : $rules;
            $data = $validator->validated();
            $accepted = [];
            foreach (array_combine(array_keys($rules), array_keys($names)) as $attribute => $name) {
                if (!isset($fields[$attribute])) {
                    continue;
                }
                [$result, $object] = $fields[$attribute];
                $path = str_replace('\.', '.', preg_split('/(?<!\\\\)\./', (string) $name));
                if ($result->email() !== null && data_get($data, $path) === $result->email()->original()) {
                    $accepted[$name] = [$result, $object, $path];
                }
            }

            $onValidated($accepted);
        });
    }

    public function validate(
        Validator $validator,
        string|int $attribute,
        string $value,
        array $parameters,
        EmailValidator $service,
        mixed $defaultType,
    ): bool {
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
        if (!isset($this->fields[$validator])) {
            return $service->isValid($value, $checks);
        }

        $result = $service->check($value, $checks);
        $this->fields[$validator][$attribute] = [$result, $type === 'object'];

        return $result->isValid();
    }
}
