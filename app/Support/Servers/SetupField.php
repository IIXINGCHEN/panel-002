<?php

namespace App\Support\Servers;

use InvalidArgumentException;

final readonly class SetupField
{
    /** @param  list<mixed>  $rules  Laravel validation rules for its text */
    public function __construct(
        public string $name,
        public string $description,
        public array $rules = [],
        public bool $required = true,
    ) {
        if (preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,39}$/D', $name) !== 1) {
            throw new InvalidArgumentException("A setup field's name is letters, digits and underscores, like apiToken: {$name} isn't.");
        }
    }

    /** @return array{name: string, description: string, required: bool} */
    public function toArray(): array
    {
        return ['name' => $this->name, 'description' => $this->description, 'required' => $this->required];
    }
}
