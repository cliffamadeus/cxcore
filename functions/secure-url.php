
<?php

/**
 * Generates a signed, URL-safe identifier.
 */
function generateSecureId($id): string
{
    $id = filter_var($id, FILTER_VALIDATE_INT);

    if ($id === false || $id <= 0) {
        throw new InvalidArgumentException('Invalid ID.');
    }

    $encodedId = base64_encode((string) $id);

    $signature = hash_hmac(
        'sha256',
        $encodedId,
        SECURE_URL_SALT
    );

    return $encodedId . '.' . $signature;
}

/**
 * Verifies a secure identifier.
 * Returns the original integer ID or false.
 */
function verifySecureId($secureId)
{
    if (!is_string($secureId) || $secureId === '') {
        return false;
    }

    $parts = explode('.', $secureId);

    if (count($parts) !== 2) {
        return false;
    }

    [$encodedId, $providedSignature] = $parts;

    // Validate signature format.
    if (!preg_match('/^[a-f0-9]{64}$/', $providedSignature)) {
        return false;
    }

    // Validate Base64 format.
    $decodedId = base64_decode($encodedId, true);

    if ($decodedId === false) {
        return false;
    }

    // Ensure canonical Base64 encoding.
    if (base64_encode($decodedId) !== $encodedId) {
        return false;
    }

    // Validate decoded ID.
    if (!ctype_digit($decodedId)) {
        return false;
    }

    $id = filter_var($decodedId, FILTER_VALIDATE_INT);

    if ($id === false || $id <= 0) {
        return false;
    }

    // Verify HMAC signature.
    $expectedSignature = hash_hmac(
        'sha256',
        $encodedId,
        SECURE_URL_SALT
    );

    if (!hash_equals($expectedSignature, $providedSignature)) {
        return false;
    }

    return $id;
}
