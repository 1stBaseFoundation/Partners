<?php
/**
 * SAMPLE TRANSACTION SCRIPT - PHP VERSION (Exchange-Ready)
 *
 * Complete transaction workflow with exchange-grade features:
 * - Backend API for all crypto operations (NO PHP crypto libraries!)
 * - UTXO lock tracking (prevents double-spends)
 * - Proper accounting for withdrawals
 *
 * Uncomment "extension=curl" in php.ini to enable curl extension
 *
 * ONE script, TWO sender account types. The wallet created by
 * sample_wallet.php has a legacy account and a post-quantum (PQ) account
 * derived from the same recovery phrase. Which path runs is decided by
 * WALLET_ADDRESS:
 *   - Legacy address: version 1 transaction, signed via
 *     POST /wallet/sign-transaction with the legacy private key. If the
 *     recipient is a PQ ("FIRST...") address the output is type P2PQ, so a
 *     legacy wallet can fund a PQ wallet in this same flow.
 *   - PQ ("FIRST...") address: version 2 transaction, P2PQ outputs only
 *     (payment and change), signed via POST /wallet/sign-transaction-pq
 *     by re-deriving the ML-DSA-44 key from FIRSTBASE_MNEMONIC. A PQ sender
 *     requires a PQ recipient.
 *
 * Features:
 * 1. Fetches UTXOs from blockchain indexer
 * 2. Filters out locked UTXOs (pending + confirmed <10 blocks)
 * 3. Signs transaction via backend (canonical hash)
 * 4. Broadcasts to mempool
 * 5. Returns the canonical on-chain tx hash for confirmation tracking
 *
 * Configuration (environment variables override the test defaults below):
 *   FIRSTBASE_WALLET_ADDRESS   sender address (legacy or FIRST...)
 *   FIRSTBASE_MNEMONIC         recovery phrase (required for PQ senders)
 *   FIRSTBASE_PRIVATE_KEY      legacy private key (legacy senders only)
 *   FIRSTBASE_PUBLIC_KEY       legacy public key (legacy senders only)
 *   FIRSTBASE_RECIPIENT        recipient address
 *   FIRSTBASE_CHANGE_ADDRESS   optional change address; when the recipient is
 *                              PQ it must be a FIRST... address (defaults to
 *                              the sender's PQ account derived from
 *                              FIRSTBASE_MNEMONIC when supplied)
 *
 * Usage: php sample_transaction_V2.php
 */

// ==========================================
// CONFIGURATION
// ==========================================

define('API_BASE', 'http://localhost:3001/api');
define('EXPLORER_API', 'http://localhost:3003/api');
define('MEMPOOL_API', 'http://localhost:4003/api');

// Wallet credentials. The defaults are the legacy test wallet; override them
// with the environment variables documented above. For a PQ sender set
// FIRSTBASE_WALLET_ADDRESS to the "postQuantum.address" printed by
// sample_wallet.php and FIRSTBASE_MNEMONIC to the wallet recovery phrase.
define('WALLET_ADDRESS', getenv('FIRSTBASE_WALLET_ADDRESS') ?: '149JLju5whdijtyJCgjd8ujaGyURaSzh4U');
define('PRIVATE_KEY', getenv('FIRSTBASE_PRIVATE_KEY') ?: '45fba9c7e4b8b098924fd7ab2eca2074d4ff5fda57c9c4ed4a74124b2824f81f');
define('PUBLIC_KEY', getenv('FIRSTBASE_PUBLIC_KEY') ?: '020e028dd3dc4ed28886b307941fcc9a9b335e9842e6b8f6303f7dcb066d676266');
define('MNEMONIC', getenv('FIRSTBASE_MNEMONIC') ?: '');

// Transaction Details
define('RECIPIENT_ADDRESS', getenv('FIRSTBASE_RECIPIENT') ?: '1NkiztfDVMRtYzBP7rj2KhP4P3yiCFn7jB');
define('AMOUNT_TO_SEND', 1000000); // units
define('CUSTOM_FEE', 20000); // units
define('UTXO_COUNT_SUFFIX', ' UTXOs\n');

// Per-transaction input caps (see "UTXO input limits" in README.md). The cap
// is on the number of inputs, not the amount. Worked backwards from the 1 MB
// block cap: a signed PQ input costs 7,716 bytes in block shape (2624-hex
// pubkey + 4840-hex signature + input fields/normalization), so
// floor((1048576 - 2048 FIT overhead - 16384 safety buffer - 1200 tx/output
// overhead) / 7716) = 133 inputs. 136 inputs measured 1,049,776 B — over the
// fit cap, so the miner skipped the tx indefinitely. Legacy inputs cost
// ~539 B each, so the 1500 wallet cap binds long before 1 MB.
define('MAX_INPUTS_LEGACY', 1500);
define('MAX_INPUTS_PQ', 133);

// The sender path is decided by the sender address format. PQ addresses are
// checksummed "FIRST..." strings (see sample_wallet.php); anything else is
// treated as a legacy address.
$isPqSender = str_starts_with(WALLET_ADDRESS, 'FIRST');
$isPqRecipient = str_starts_with(RECIPIENT_ADDRESS, 'FIRST');

if ($isPqSender && MNEMONIC === '') {
    die("❌ PQ sender selected (FIRST...), but no recovery phrase is configured.\n" .
        "   Set FIRSTBASE_MNEMONIC to the phrase printed by sample_wallet.php.\n");
}
if ($isPqSender && !$isPqRecipient) {
    die("❌ PQ transactions require a PQ (FIRST...) recipient: P2PQ outputs are the only\n" .
        "   spendable outputs a PQ sender can create. Use a legacy sender to pay a legacy address.\n");
}

// ==========================================
// UTILITY FUNCTIONS
// ==========================================

function httpRequest($url, $method = 'GET', $data = null) {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
    
    if ($data !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data));
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
    }
    
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    
    if ($httpCode >= 400) {
        echo "❌ HTTP Error $httpCode: $response\n";
        return null;
    }
    
    return json_decode($response, true);
}

// ==========================================
// MAIN TRANSACTION FLOW
// ==========================================

echo "🚀 PHP TRANSACTION SCRIPT (Library-Free)\n";
echo str_repeat('=', 60) . "\n";
echo "📡 APIs:\n";
echo "   Node:     " . API_BASE . "\n";
echo "   Explorer: " . EXPLORER_API . "\n";
echo "   Mempool:  " . MEMPOOL_API . "\n";
echo "💸 Transaction:\n";
echo "   Amount:   " . AMOUNT_TO_SEND . " units\n";
echo "   Fee:      " . CUSTOM_FEE . " units\n";
echo str_repeat('=', 60) . "\n\n";

// Step 1: Wallet Info
echo "👤 Step 1: Wallet Information\n";
echo "──────────────────────────────────────────\n";
echo "   Address: " . WALLET_ADDRESS . "\n";
echo "   Type:    " . ($isPqSender ? "Post-quantum (ML-DSA-44, P2PQ)" : "Legacy (secp256k1)") . "\n";
if (!$isPqSender) {
    echo "   PubKey:  " . substr(PUBLIC_KEY, 0, 32) . "...\n";
    echo "   PrivKey: [HIDDEN]\n";
}
echo "   Recipient: " . RECIPIENT_ADDRESS . ($isPqRecipient ? " (PQ / P2PQ)" : "") . "\n\n";

// Step 2: Fetch UTXOs from Indexer (with retry)
echo "🔍 Step 2: Fetch UTXOs from Indexer\n";
echo "──────────────────────────────────────────\n";

$maxRetries = 3; // 3 retries at 5-minute intervals = 15 minutes
$retryDelay = 300; // 5 minutes
$allUtxos = null;

for ($retry = 0; $retry <= $maxRetries; $retry++) {
    $utxoResponse = httpRequest(EXPLORER_API . "/explorer/addresses/" . WALLET_ADDRESS . "/utxos");
    
    if ($utxoResponse && $utxoResponse['success'] && !empty($utxoResponse['utxos'])) {
        $allUtxos = $utxoResponse['utxos'];
        break;
    }
    
    if ($retry < $maxRetries) {
        echo "   ⚠️  No UTXOs found (attempt " . ($retry + 1) . "/" . ($maxRetries + 1) . ")\n";
        echo "   ⏳ Waiting {$retryDelay}s for indexer to update...\n";
        sleep($retryDelay);
    }
}

if (!$allUtxos || empty($allUtxos)) {
    die("\n❌ No UTXOs found after " . ($maxRetries + 1) . " attempts (15 minutes).\n" .
        "   Possible causes:\n" .
        "   • Wallet has no confirmed balance\n" .
        "   • Previous transaction not yet indexed\n" .
        "   • Indexer synchronization delay\n\n");
}

echo "   ✅ Found " . count($allUtxos) . " confirmed UTXOs\n\n";

// Step 2b: Fetch Locked UTXOs from Mempool (with retry for spendable)
echo "🔒 Step 2b: Fetch Locked UTXOs from Mempool\n";
echo "──────────────────────────────────────────\n";

$maxSpendableRetries = 3; // 3 retries at 5-minute intervals = 15 minutes
$spendableRetryDelay = 300; // 5 minutes
$utxos = null;

for ($spendableRetry = 0; $spendableRetry <= $maxSpendableRetries; $spendableRetry++) {
    $lockedResponse = httpRequest(MEMPOOL_API . "/mempool/locked-utxos?address=" . urlencode(WALLET_ADDRESS));
    
    $lockedUtxoSet = [];
    if ($lockedResponse && $lockedResponse['success'] && !empty($lockedResponse['lockedUTXOs'])) {
        foreach ($lockedResponse['lockedUTXOs'] as $lockedInfo) {
            $lockedUtxoSet[$lockedInfo['utxo']] = true;
        }
    }
    
    // Filter out locked UTXOs
    $utxos = array_filter($allUtxos, function($utxo) use ($lockedUtxoSet) {
        $utxoKey = $utxo['txid'] . ':' . $utxo['vout'];
        return !isset($lockedUtxoSet[$utxoKey]);
    });
    
    // Re-index array after filtering
    $utxos = array_values($utxos);
    
    // If we have spendable UTXOs, break out of retry loop
    if (!empty($utxos)) {
        if (!empty($lockedUtxoSet)) {
            echo "   ⚠️  Found " . count($lockedUtxoSet) . " locked UTXOs\n";
            echo "   Sources: Pending mempool + Confirmed (<10 blocks)\n";
        } else {
            echo "   ✅ No locked UTXOs\n";
        }
        break;
    }
    
    // All UTXOs are locked - retry if we haven't exhausted attempts
    if ($spendableRetry < $maxSpendableRetries) {
        echo "   ⚠️  All UTXOs locked (attempt " . ($spendableRetry + 1) . "/" . ($maxSpendableRetries + 1) . ")\n";
        echo "   📊 Analysis:\n";
        echo "      - Total Confirmed:  " . count($allUtxos) . " UTXOs\n";
        echo "      - Locked:           " . count($lockedUtxoSet) . " UTXOs\n";
        echo "      - Spendable:        0 UTXOs\n";
        echo "   ⏳ Waiting {$spendableRetryDelay}s for UTXOs to unlock...\n\n";
        sleep($spendableRetryDelay);
    }
}

echo "   📊 Analysis:\n";
echo "      - Total Confirmed:  " . count($allUtxos) . " UTXOs\n";
echo "      - Locked:           " . count($lockedUtxoSet) . " UTXOs\n";
echo "      - Spendable:        " . count($utxos) . " UTXOs\n";

if (empty($utxos)) {
    die("\n❌ No spendable UTXOs available after " . ($maxSpendableRetries + 1) . " attempts (15 minutes).\n" .
        "   All UTXOs are locked in pending/recent transactions.\n" .
        "   Possible causes:\n" .
        "   • Too many rapid withdrawals\n" .
        "   • Recent transactions not yet confirmed (need 10 confirmations)\n" .
        "   • Insufficient UTXO count for transaction volume\n\n" .
        "   RECOMMENDATIONS:\n" .
        "   • Wait for pending transactions to confirm\n" .
        "   • Fund wallet with more UTXOs\n" .
        "   • Implement UTXO consolidation during low-traffic periods\n\n");
}

echo "\n";

// Step 3: Fetch Current Height
echo "📏 Step 3: Fetch Current Height\n";
echo "──────────────────────────────────────────\n";
$heightResponse = httpRequest(API_BASE . "/blockchain/latest");
$currentHeight = $heightResponse['block']['header']['height'] ?? 0;
// NOTE: lockTime is now set by the signer as a RELATIVE block count (how many confirmations
// must pass before the output is spendable). The miner no longer overrides it.
// Set it to any non-negative value you want here.
$targetLockTime = 10;
echo "   ✅ Current Height: $currentHeight\n";
echo "   🔐 Target LockTime: $targetLockTime blocks\n\n";

// Step 4: Build Transaction
echo "📝 Step 4: Build Transaction\n";
echo "──────────────────────────────────────────\n";

// Sort UTXOs by value (largest first)
usort($utxos, function($a, $b) {
    return $b['value'] - $a['value'];
});

$targetAmount = AMOUNT_TO_SEND + CUSTOM_FEE;
$maxInputs = $isPqSender ? MAX_INPUTS_PQ : MAX_INPUTS_LEGACY;
$selectedUtxos = [];
$totalInput = 0;

foreach ($utxos as $utxo) {
    if (count($selectedUtxos) >= $maxInputs) break;
    $selectedUtxos[] = $utxo;
    $totalInput += $utxo['value'];
    if ($totalInput >= $targetAmount) break;
}

if ($totalInput < $targetAmount && count($selectedUtxos) >= $maxInputs && count($utxos) > $maxInputs) {
    die("❌ Transaction would exceed the {$maxInputs}-input limit for " . ($isPqSender ? "PQ" : "legacy") . " senders.\n" .
        "   The wallet holds {$totalInput} units across the first {$maxInputs} UTXOs, but the rest are unreachable in one transaction.\n" .
        "   Split the payment into multiple transactions, or consolidate UTXOs into fewer, larger outputs first (see README \"UTXO input limits\").\n");
}

if ($totalInput < $targetAmount) {
    die("❌ Insufficient funds. Need: $targetAmount, Have: $totalInput\n");
}

$changeAmount = $totalInput - AMOUNT_TO_SEND - CUSTOM_FEE;
echo "   Selected " . count($selectedUtxos) . " UTXOs\n";
echo "   Total Input: $totalInput units\n";
echo "   Change:      $changeAmount units\n\n";

// Build inputs
$inputs = array_map(function($utxo) {
    return [
        'txid' => $utxo['txid'],
        'vout' => $utxo['vout'],
        'sequence' => 0xffffffff,
        'value' => $utxo['value'],
        'address' => WALLET_ADDRESS
    ];
}, $selectedUtxos);

// Build outputs. Destination type follows the recipient address format:
// FIRST... recipients get P2PQ outputs, legacy recipients get P2PKH.
// Consensus requires a transaction with ANY P2PQ output to have only
// P2PQ/MESSAGE outputs, so a legacy sender paying a PQ recipient must send
// its change to a PQ address too (not back to its legacy P2PKH address).
$recipientType = $isPqRecipient ? 'P2PQ' : 'P2PKH';

// Resolve the change address. A PQ sender's change returns to its own PQ
// address. A legacy sender paying a PQ recipient needs a PQ change address:
// take FIRSTBASE_CHANGE_ADDRESS, or derive the sender's PQ account from
// FIRSTBASE_MNEMONIC via /wallet/recover. With no PQ change address there is
// no valid change output (the transaction would be rejected).
$changeAddress = getenv('FIRSTBASE_CHANGE_ADDRESS') ?: '';
if ($changeAddress === '') {
    if ($isPqSender || !$isPqRecipient) {
        $changeAddress = WALLET_ADDRESS;
    } elseif (MNEMONIC !== '') {
        $recoverResponse = httpRequest(API_BASE . '/wallet/recover', 'POST', ['mnemonic' => MNEMONIC]);
        $changeAddress = $recoverResponse['wallet']['postQuantum']['address'] ?? '';
    }
    if ($changeAddress === '') {
        die("❌ A legacy sender paying a PQ recipient needs a PQ change address.\n" .
            "   Set FIRSTBASE_CHANGE_ADDRESS to your FIRST... (PQ) address, or set\n" .
            "   FIRSTBASE_MNEMONIC so the script can derive it via /wallet/recover.\n");
    }
}
$changeIsPq = str_starts_with($changeAddress, 'FIRST');
if ($isPqRecipient && !$changeIsPq) {
    die("❌ A PQ payment requires a PQ (FIRST...) change address; FIRSTBASE_CHANGE_ADDRESS is not one.\n");
}
if (!$isPqRecipient && $changeIsPq) {
    die("❌ A legacy payment requires a legacy change address; FIRSTBASE_CHANGE_ADDRESS is a PQ address.\n");
}
$changeType = $changeIsPq ? 'P2PQ' : 'P2PKH';

$outputs = [
    [
        'value' => AMOUNT_TO_SEND,
        'address' => RECIPIENT_ADDRESS,
        'type' => $recipientType,
        'scriptPubKey' => '',
        'tag' => ''
    ]
];

// Add change output if greater than dust limit (2000 units)
if ($changeAmount > 2000) {
    $outputs[] = [
        'value' => $changeAmount,
        'address' => $changeAddress,
        'type' => $changeType,
        'scriptPubKey' => '',
        'tag' => ''
    ];
}

// PQ spends are version 2 transactions; legacy spends stay version 1.
$unsignedTransaction = [
    'version' => $isPqSender ? 2 : 1,
    'type' => 'transfer',
    'inputs' => $inputs,
    'outputs' => $outputs,
    'lockTime' => $targetLockTime
];

echo "   Inputs:  " . count($inputs) . "\n";
echo "   Outputs: " . count($outputs) . "\n\n";

// Step 5: Sign Transaction via Backend API
echo "🔏 Step 5: Sign Transaction (via Backend API)\n";
echo "──────────────────────────────────────────\n";

if ($isPqSender) {
    // PQ path: the node re-derives the ML-DSA-44 key from the recovery phrase
    // and signs the version 2 transaction. previousOutputs tells the signer
    // which stored outputs the inputs spend; the mempool re-verifies them.
    // Only ever send the phrase to your own local node (see README).
    $previousOutputs = array_map(function($utxo) {
        return [
            'txid' => $utxo['txid'],
            'vout' => $utxo['vout'],
            'address' => $utxo['address'] ?? WALLET_ADDRESS,
            'value' => $utxo['value'],
            'type' => $utxo['type'] ?? 'P2PQ'
        ];
    }, $selectedUtxos);

    $signRequest = [
        'mnemonic' => MNEMONIC,
        'transaction' => $unsignedTransaction,
        'previousOutputs' => $previousOutputs
    ];
    $signResponse = httpRequest(API_BASE . "/wallet/sign-transaction-pq", 'POST', $signRequest);
} else {
    // Legacy path: sign with the secp256k1 private key.
    $signRequest = [
        'privateKey' => PRIVATE_KEY,
        'publicKey' => PUBLIC_KEY,
        'transaction' => $unsignedTransaction
    ];
    $signResponse = httpRequest(API_BASE . "/wallet/sign-transaction", 'POST', $signRequest);
}

if (!$signResponse || !$signResponse['success']) {
    $error = $signResponse['error'] ?? 'Unknown error';
    die("❌ Signing failed: $error\n");
}

$signedTransaction = $signResponse['signedTransaction'];
$signature = $signResponse['signature'];
$txHash = $signResponse['txHash'];

echo "   ✅ Transaction signed!\n";
echo "   Signature: " . substr($signature, 0, 32) . "...\n";
echo "   TX Hash:   $txHash\n\n";

// Step 6: Broadcast Transaction
echo "📤 Step 6: Broadcast to Mempool\n";
echo "──────────────────────────────────────────\n";

$broadcastResponse = httpRequest(MEMPOOL_API . "/mempool/add", 'POST', $signedTransaction);

if ($broadcastResponse && ($broadcastResponse['success'] ?? false)) {
    // The signed txHash is the canonical on-chain hash (same as what gets mined).
    $txHash = $broadcastResponse['txid'] ?? $txHash;
    
    echo "\n✅ SUCCESS: Transaction Accepted!\n";
    echo str_repeat('=', 60) . "\n";
    echo "   TX Hash (canonical): $txHash\n";
    echo "   Status:              In Mempool (Pending Mining)\n";
    echo str_repeat('=', 60) . "\n\n";
    
    echo "ℹ️  EXCHANGE ACCOUNTING NOTES:\n";
    echo "   • Record the TX Hash above in your database — it is the canonical on-chain identifier\n";
    echo "   • Use it for blockchain explorer queries: " . EXPLORER_API . "/explorer/transactions/$txHash\n";
    echo "   • Poll /explorer/transactions/$txHash to confirm and read blockHeight/confirmations\n";
    echo "   • Withdrawal is spendable once confirmations >= 10\n\n";
    
} else {
    echo "\n❌ FAILED: Transaction Rejected\n";
    echo "   Reason: " . ($broadcastResponse['error'] ?? 'Unknown') . "\n\n";
}

echo str_repeat('=', 60) . "\n";
?>

