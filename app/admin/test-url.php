<?php
require '../../config/config.php';

// 1. Check if the salt is defined
echo "<h3>1. Checking Configuration:</h3>";
if (defined('SECURE_URL_SALT')) {
    echo "<span style='color:green;'>✓ SECURE_URL_SALT is defined.</span><br>";
} else {
    echo "<span style='color:red;'>✗ SECURE_URL_SALT is NOT defined in config.php or .env!</span><br>";
}

// 2. Check if the functions exist
echo "<h3>2. Checking Functions:</h3>";
if (function_exists('generateSecureId') && function_exists('verifySecureId')) {
    echo "<span style='color:green;'>✓ generateSecureId and verifySecureId exist.</span><br>";
} else {
    echo "<span style='color:red;'>✗ Functions NOT found! Check if config.php correctly requires secure-url.php.</span><br>";
    echo "<em>Checking config.php path...</em><br>";
    $path = __DIR__ . '/../../../config/config.php';
    if (file_exists($path)) {
        echo "Config file found at: " . realpath($path) . "<br>";
    }
    exit; // Stop here if functions are missing
}

// 3. Test the generation and verification
echo "<h3>3. Testing Logic:</h3>";
$originalId = 14;
$secureId = generateSecureId($originalId);

echo "Original ID: <strong>$originalId</strong><br>";
echo "Secure URL String: <strong>$secureId</strong><br><br>";

// Simulate a valid URL request
$verifiedValid = verifySecureId($secureId);
if ($verifiedValid === $originalId) {
    echo "<span style='color:green;'>✓ Valid URL Verification: Passed (Returned $verifiedValid)</span><br>";
} else {
    echo "<span style='color:red;'>✗ Valid URL Verification: Failed!</span><br>";
}

// Simulate a tampered URL request (changing the ID but keeping the old signature)
$parts = explode('.', $secureId);
$tamperedId = base64_encode(10) . '.' . $parts[1]; // Change ID from 14 to 10
$verifiedTampered = verifySecureId($tamperedId);

if ($verifiedTampered === false) {
    echo "<span style='color:green;'>✓ Tampered URL Verification: Blocked (Correctly returned false)</span><br>";
} else {
    echo "<span style='color:red;'>✗ Tampered URL Verification: Failed (Allowed tampered ID: $verifiedTampered)</span><br>";
}
?>