<?php

declare(strict_types=1);

namespace Zephyrus\Validation;

final class FormValidator
{
    /** @var array<string, Rule[]> */
    private array $fields;

    /**
     * @param array<string, Rule[]> $fields
     */
    public function __construct(array $fields = [])
    {
        $this->fields = $fields;
    }

    /**
     * Adds or replaces the rules for the given field name (immutable).
     *
     * @param Rule[] $rules
     */
    #[\NoDiscard]
    public function withField(string $name, array $rules): self
    {
        $clone = clone $this;
        $clone->fields[$name] = $rules;
        return $clone;
    }

    /**
     * Adds or replaces multiple field rule sets (immutable).
     *
     * @param array<string, Rule[]> $fields
     */
    #[\NoDiscard]
    public function withFields(array $fields): self
    {
        $clone = clone $this;
        foreach ($fields as $name => $rules) {
            $clone->fields[$name] = $rules;
        }
        return $clone;
    }

    /**
     * Merges the fields of $sub under "$prefix." (immutable): with prefix 'address', a 'city' field becomes 'address.city'.
     */
    #[\NoDiscard]
    public function withNested(string $prefix, self $sub): self
    {
        $clone = clone $this;
        foreach ($sub->fields as $name => $rules) {
            $clone->fields["{$prefix}.{$name}"] = $rules;
        }
        return $clone;
    }

    /**
     * Validates $data: every failing rule adds its message. A "." in a field name reads nested arrays.
     * A field without a required() rule is skipped when its value is null or ''.
     *
     * @param array<string, mixed> $data
     */
    public function validate(#[\SensitiveParameter] array $data): ErrorBag
    {
        $bag = new ErrorBag();
        foreach ($this->fields as $field => $rules) {
            $value = str_contains($field, '.')
                ? $this->resolveDotPath($data, $field)
                : ($data[$field] ?? null);

            if (!$this->hasRequiredRule($rules) && ($value === null || $value === '')) {
                continue;
            }

            foreach ($rules as $rule) {
                if (!$rule->test($value)) {
                    $bag->add($field, $rule->errorMessage());
                }
            }
        }
        return $bag;
    }

    /**
     * Validates the payload and throws ValidationException when any field fails.
     *
     * @param array<string, mixed> $data
     *
     * @throws ValidationException
     */
    public function validateOrFail(#[\SensitiveParameter] array $data): ErrorBag
    {
        $bag = $this->validate($data);

        if ($bag->hasErrors()) {
            throw ValidationException::fromErrorBag($bag);
        }

        return $bag;
    }

    /**
     * @return array<string, Rule[]>
     */
    public function fields(): array
    {
        return $this->fields;
    }

    /** @param Rule[] $rules */
    private function hasRequiredRule(array $rules): bool
    {
        foreach ($rules as $rule) {
            if ($rule->tag() === 'required') {
                return true;
            }
        }
        return false;
    }

    /** @param array<string, mixed> $data */
    private function resolveDotPath(#[\SensitiveParameter] array $data, string $path): mixed
    {
        $keys    = explode('.', $path);
        $current = $data;
        foreach ($keys as $key) {
            if (!is_array($current) || !array_key_exists($key, $current)) {
                return null;
            }
            $current = $current[$key];
        }
        return $current;
    }
}
