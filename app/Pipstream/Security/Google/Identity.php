<?php

namespace App\Pipstream\Security\Google;

/** Who Google says the person is: its id for them (sub), their verified email and name. */
final class Identity
{
    public function __construct(public string $id, public string $email, public string $name) {}

    public function toArray(): array
    {
        return ['id' => $this->id, 'email' => $this->email, 'name' => $this->name];
    }

    public static function from(array $a): self
    {
        return new self((string) $a['id'], (string) $a['email'], (string) $a['name']);
    }
}
