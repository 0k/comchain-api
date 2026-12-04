<?php

/**
 * Submit a raw transaction to ``api.php``'s ``sendRawTransaction`` in a
 * separate PHP process, against a fake node instead of geth.
 *
 * The account state of the currency contracts comes from $state, a map
 * of contract address => [call data => result], with a zero word for
 * any other call. The API reads it either from the node (``eth_call``)
 * or through its own HTTP ``ethCall`` endpoint (``getAccountStatus``...
 * in checkAdmin.php, which use curl): curl stand-ins answer the latter
 * from the same $state, and any other HTTP lookup (``getCurrency``)
 * with an empty JSON object. The fake node accepts
 * ``eth_sendRawTransaction``. Network functions are disabled in the
 * process, so nothing can reach a real node or server. Redefining the
 * curl functions needs PHP >= 8.
 *
 * @return array ['response' => decoded API response, or null when the
 *               process stopped after forwarding (no Cassandra here),
 *               'calls' => list of [method, params] sent to the node]
 */
function submitToApi($raw, array $state = [])
{
    if (!canSubmitToApi()) {
        throw new LogicException('Submitting to the API needs PHP >= 8');
    }
    $script = <<<'PHP'
$input = json_decode(stream_get_contents(STDIN), true);
$_REQUEST = [];
function contractState($contract, $data) {
    global $input;
    return $input['state'][strtolower($contract)][strtolower($data)] ?? '0x' . str_repeat('0', 64);
}
function curl_init() { return new ArrayObject(); }
function curl_setopt($handle, $option, $value) { $handle[$option] = $value; return true; }
function curl_exec($handle) {
    parse_str($handle[CURLOPT_POSTFIELDS] ?? '', $fields);
    if (!isset($fields['ethCall']['to'], $fields['ethCall']['data'])) {
        return '{}';
    }
    $result = contractState($fields['ethCall']['to'], $fields['ethCall']['data']);
    return json_encode(['error' => false, 'msg' => '', 'data' => $result]);
}
function curl_close($handle) {}
ob_start();
require 'api.php';
ob_end_clean();

class FakeNode {
    public $calls = [];
    public function __call($method, $params) {
        $this->calls[] = [$method, $params];
        if ($method === 'eth_call') {
            return ['result' => contractState($params[0]['to'], $params[0]['data'])];
        }
        if ($method === 'eth_sendRawTransaction') {
            return ['result' => '0x' . str_repeat('ab', 32)];
        }
        return ['error' => ['message' => "FakeNode: unexpected $method"]];
    }
}

$node = new FakeNode();
$response = null;
try {
    $response = json_decode(sendRawTransaction($input['raw'], $node), true);
} catch (Throwable $e) {
    // After forwarding, the API stores the transaction in Cassandra,
    // which is not available here.
}
echo json_encode(['response' => $response, 'calls' => $node->calls]);
PHP;

    $command = escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -d allow_url_fopen=0'
        . ' -d disable_functions=curl_init,curl_setopt,curl_exec,curl_close,curl_multi_init,'
        . 'fsockopen,pfsockopen,stream_socket_client,socket_connect'
        . ' -r ' . escapeshellarg($script);
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, dirname(__DIR__, 2));
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start PHP');
    }
    $lowered = [];
    foreach ($state as $contract => $calls) {
        $lowered[strtolower($contract)] = array_change_key_case($calls, CASE_LOWER);
    }
    fwrite($pipes[0], json_encode(['raw' => $raw, 'state' => (object) $lowered]));
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    $result = json_decode($stdout, true);
    if ($status !== 0 || !is_array($result)) {
        throw new RuntimeException("API process failed ($status): $stdout $stderr");
    }
    return $result;
}

/** Call data of the getter $selector with address arguments, as checkAdmin.php builds it. */
function ethCallData($selector, ...$addresses)
{
    return '0x' . $selector . implode('', array_map(function ($address) {
        return str_pad(strtolower(substr($address, 2)), 64, '0', STR_PAD_LEFT);
    }, $addresses));
}

function canSubmitToApi()
{
    return PHP_VERSION_ID >= 80000;
}

/** Names of the node methods called, in order. */
function nodeMethods(array $result)
{
    return array_map(function ($call) { return $call[0]; }, $result['calls']);
}
