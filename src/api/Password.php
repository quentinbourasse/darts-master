<?php

declare(strict_types=1);

namespace DartsMaster\Api;

// Même règle à l'inscription et au remplacement. Conserver les espaces saisis.
function passwordIssue(#[\SensitiveParameter] mixed $password, #[\SensitiveParameter] mixed $confirmation): ?string
{
    if (!is_string($password) || !preg_match('/\A[^\x00]{15,128}\z/u', $password)) {
        return 'invalid_password';
    }
    return $confirmation === $password ? null : 'password_mismatch';
}

function hashAccountPassword(#[\SensitiveParameter] string $password): string
{
    return password_hash($password, PASSWORD_ARGON2ID,
        ['memory_cost' => 19456, 'time_cost' => 2, 'threads' => 1]);
}
