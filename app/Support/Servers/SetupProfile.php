<?php

namespace App\Support\Servers;

use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final readonly class SetupProfile
{
    private const int MAX_VALUE = 4096;

    /**
     * @param  list<SetupField>  $fields
     * @param  Closure(array<string, string>): list<string>  $lines  given the values already quoted for the shell
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $description,
        public array $fields,
        private Closure $lines,
    ) {
        if (preg_match('/^[a-z][a-z0-9-]{0,39}$/D', $key) !== 1) {
            throw new InvalidArgumentException("A setup profile's key is lowercase with dashes, like my-app: {$key} isn't.");
        }
    }

    /** @return array{key: string, label: string, description: string, fields: list<array{name: string, description: string, required: bool}>} */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label,
            'description' => $this->description,
            'fields' => array_map(fn (SetupField $field) => $field->toArray(), $this->fields),
        ];
    }

    /**
     * @param  array<array-key, mixed>  $values
     *
     * @throws ValidationException
     */
    public function script(#[\SensitiveParameter] array $values): string
    {
        $names = array_column($this->fields, 'name');
        if (array_diff(array_keys($values), $names) !== []) {
            throw ValidationException::withMessages(['setup' => $names === []
                ? "The setup profile {$this->key} takes no values."
                : "The setup profile {$this->key} only takes these values: ".implode(', ', $names).'.']);
        }

        // A line break in a value, Unicode ones included, would end the YAML block the script is in.
        $rules = [];
        foreach ($this->fields as $field) {
            $rules[$field->name] = ['bail', $field->required ? 'required' : 'nullable', 'string', 'max:'.self::MAX_VALUE, 'not_regex:/[\p{Cc}\p{Zl}\p{Zp}]/u', ...$field->rules];
        }
        $valid = Validator::make($values, $rules, attributes: array_combine($names, $names))->validate();

        return implode("\n", ($this->lines)(array_map(self::quote(...), array_filter($valid, is_string(...)))));
    }

    private static function quote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }
}
