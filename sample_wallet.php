<?php
/**
 * SAMPLE WALLET CREATION - PHP VERSION
 *
 * Creates ONE wallet from ONE recovery phrase. The wallet has two accounts
 * derived separately from the same phrase:
 *   - Legacy account: secp256k1, address returned as "address".
 *   - Post-quantum (PQ) account: ML-DSA-44, address returned as
 *     "postQuantum.address" (starts with "FIRST", addressVersion 1).
 *
 * This script then recovers the wallet from the phrase and verifies that
 * both accounts are reproduced exactly. The PQ secret key is never returned
 * by the API and cannot be exported: PQ signing re-derives it from the
 * phrase (see sample_transaction_V2.php). Only the legacy private/public
 * key pair is included when the create call passes includeKeys=true.
 *
 * Usage: php sample_wallet.php [API base URL]
 *        (default http://localhost:3001/api)
 *
 * WARNING: only run this against a node you trust (localhost / your own
 * node). With includeKeys=true the legacy private key is returned, and the
 * recovery phrase itself is the master secret for BOTH accounts.
 */

function requestWallet(string $url, array $body): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('Could not initialize cURL.');
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS => json_encode((object) $body, JSON_THROW_ON_ERROR),
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 30,
    ]);

    $response = curl_exec($ch);
    if ($response === false) {
        throw new RuntimeException('Could not reach the wallet API: ' . curl_error($ch));
    }

    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $data = json_decode($response, true);
    if ($status < 200 || $status >= 300 || ($data['success'] ?? false) !== true) {
        throw new RuntimeException("Wallet API request failed (HTTP $status): $url");
    }
    if (!is_array($data['wallet'] ?? null)) {
        throw new RuntimeException('Wallet API returned no wallet record.');
    }

    return $data['wallet'];
}

try {
    if (!extension_loaded('curl')) {
        throw new RuntimeException('Enable the PHP cURL extension before running this sample.');
    }

    $apiBase = rtrim($argv[1] ?? 'http://localhost:3001/api', '/');

    // 1. Create the wallet (legacy account + PQ account from one phrase).
    $created = requestWallet($apiBase . '/wallet/create?includeKeys=true', []);
    $mnemonic = $created['mnemonic'] ?? '';
    $pq = $created['postQuantum'] ?? [];

    if ($mnemonic === '' || !str_starts_with($pq['address'] ?? '', 'FIRST') ||
        empty($pq['publicKey']) || empty($created['address'])) {
        throw new RuntimeException(
            'Create response is missing the recovery phrase, the legacy address, ' .
            'or the PQ wallet fields. Is the node running a PQ-capable build?'
        );
    }

    echo "✅ WALLET CREATED\n";
    echo str_repeat('=', 60) . "\n";
    echo "📝 Mnemonic:          " . $mnemonic . "\n";
    echo "📍 Legacy address:    " . $created['address'] . "\n";
    echo "🔑 Legacy private key: " . ($created['privateKey'] ?? '') . "\n";
    echo "🔑 Legacy public key: " . ($created['publicKey'] ?? '') . "\n";
    echo "📍 PQ address:        " . $pq['address'] . "\n";
    echo "🔐 PQ algorithm:      " . ($pq['algorithm'] ?? '') .
         " (address version " . ($pq['addressVersion'] ?? '') . ")\n";
    echo "🔑 PQ public key:     " . $pq['publicKey'] . "\n";
    // The API never returns the PQ secret key: it is re-derived from the
    // mnemonic on the node for each /wallet/sign-transaction-pq call.
    echo "🔑 PQ private key:    (not exported — derived from mnemonic at signing)\n";

    // 2. Recover from the phrase alone and verify both accounts reproduce.
    $recovered = requestWallet($apiBase . '/wallet/recover', [
        'mnemonic' => $mnemonic,
        'accountIndex' => $created['accountIndex'],
        'addressIndex' => $created['addressIndex'],
    ]);
    $recoveredPq = $recovered['postQuantum'] ?? [];

    foreach (['address', 'publicKey', 'algorithm', 'addressVersion'] as $field) {
        if (!isset($pq[$field], $recoveredPq[$field]) || $pq[$field] !== $recoveredPq[$field]) {
            throw new RuntimeException("Recovered PQ wallet differs in $field.");
        }
    }
    if (($recovered['address'] ?? null) !== $created['address']) {
        throw new RuntimeException('Recovered legacy address differs.');
    }

    echo "\nPASS: Recovery reproduced the legacy address and the PQ address/public key.\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'FAIL: ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
