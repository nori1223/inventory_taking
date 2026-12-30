<?php

namespace App\Hashing;

use Illuminate\Hashing\Argon2IdHasher;
use SensitiveParameter;

class InventoryPasswordHasher extends Argon2IdHasher
{
    public function check(#[SensitiveParameter] $value, $hashedValue, array $options = []): bool
    {
        if ($hashedValue && $this->info($hashedValue)['algoName'] === 'bcrypt') {
            // Prevent bcrypt from matching only the prefix of a supplied password.
            return strlen($value) <= 72 && ! str_contains($value, "\0") && password_verify($value, $hashedValue);
        }

        return parent::check($value, $hashedValue, $options);
    }
}
