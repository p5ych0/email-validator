<?php

declare(strict_types=1);

namespace P5ych0\EmailValidator;

use Illuminate\Support\ValidatedInput;

/** Opt a Laravel FormRequest into typed safe_email values and access to the original check results. */
trait HasEmailValues
{
    /** @var array<string|int, array{ValidationResult, bool, list<string>}> */
    private array $validatedEmailFields = [];

    protected function getValidatorInstance()
    {
        $validator = parent::getValidatorInstance();
        $this->container->make(ValidatedEmails::class)->track($validator, function (#[\SensitiveParameter] array $fields): void {
            $this->validatedEmailFields = $fields;
        });

        return $validator;
    }

    public function emailResult(string|int $field): ?ValidationResult
    {
        return $this->validatedEmailFields[$field][0] ?? null;
    }

    public function validated($key = null, $default = null)
    {
        $data = parent::validated();
        foreach ($this->validatedEmailFields as [$result, $object, $path]) {
            if ($object && data_get($data, $path) === $result->email()->original()) {
                data_set($data, $path, $result->email());
            }
        }

        return data_get($data, $key, $default);
    }

    public function safe(?array $keys = null)
    {
        $safe = new ValidatedInput($this->validated());

        return $keys === null ? $safe : $safe->only($keys);
    }

    public function __get($key)
    {
        $value = parent::__get($key);
        $field = str_replace('.', '\.', (string) $key);
        if ($this->validatedEmailFields[$field][1] ?? false) {
            $email = $this->emailResult($field)->email();
            if ($value === $email->original()) {
                return $email;
            }
        }

        return $value;
    }
}
