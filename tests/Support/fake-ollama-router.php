<?php

declare(strict_types=1);

// Router script of tests/Support/FakeOllamaServer: a stand-in for Ollama's HTTP
// API AND for Ollama's model registry, so tests never touch the real instance
// (a pull there can download GB) or registry.ollama.ai.
//
// State file (FAKE_OLLAMA_STATE), JSON:
//   models        [{name, digest, size, modified_at?}]  what GET /api/tags lists
//   catalog       [name]                  what exists "in the registry" (pullable)
//   newDigests    {name: digest}          a pull of this name leaves this digest behind
//   registry      {name:tag: body}        manifest bodies of GET /v2/<repo>/manifests/<tag>;
//                                         a pull leaves sha256(body) as the local digest
//   registryStatus int                    answer every manifest request with this HTTP status
//   pullDelayMs   int                     how long a pull takes
//   pullAbort     bool                    a streamed pull ends after two layers without "success"
//   pulls         [name]                  written by the server: every pull request it saw
//   notifications [{title, body}]         written by the server: what was POSTed to /ntfy/<topic>
//   uploads       [{path, method, body, authorization, contentType}]  written by the server: requests to /diag/...
//
// Special path prefixes: /html/ answers with a web page, /empty/ with an empty
// 200, /nomodels/ with JSON that has no "models" key.

$stateFile = (string) getenv('FAKE_OLLAMA_STATE');
$state = json_decode((string) file_get_contents($stateFile), true);
$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (str_starts_with($path, '/html/')) {
    header('Content-Type: text/html');
    echo '<html><body>This is not Ollama</body></html>';

    return;
}
if (str_starts_with($path, '/empty/')) {
    return;
}

$normalize = static fn (string $n): string => str_contains($n, ':') ? $n : $n . ':latest';

// --- a notification sink (ntfy): POST /ntfy/<topic> is remembered as {title, body} ---
if (str_starts_with($path, '/ntfy/')) {
    $state = json_decode((string) file_get_contents($stateFile), true);
    $state['notifications'][] = ['title' => (string) ($_SERVER['HTTP_TITLE'] ?? ''), 'body' => (string) file_get_contents('php://input')];
    file_put_contents($stateFile, json_encode($state), LOCK_EX);
    echo '{}';

    return;
}

// --- a receiver for diagnostic reports: POST /diag/ok (200), /diag/redirect (302 to another host), /diag/fail (500);
//     every request is remembered as {path, body, authorization, contentType} ---
if (str_starts_with($path, '/diag/')) {
    $state = json_decode((string) file_get_contents($stateFile), true);
    $state['uploads'][] = [
        'path' => $path,
        'method' => $_SERVER['REQUEST_METHOD'],
        'body' => (string) file_get_contents('php://input'),
        'authorization' => (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''),
        'contentType' => (string) ($_SERVER['CONTENT_TYPE'] ?? ''),
    ];
    file_put_contents($stateFile, json_encode($state), LOCK_EX);
    if ($path === '/diag/redirect') {
        header('Location: http://127.0.0.1:1/elsewhere', true, 302);

        return;
    }
    http_response_code($path === '/diag/fail' ? 500 : 200);
    echo '{"ok": true}';

    return;
}

// --- a stand-in for n8n's public API: /api/v1/workflows with the key "good-key" ---
if (str_starts_with($path, '/api/v1/workflows')) {
    header('Content-Type: application/json');
    if (($_SERVER['HTTP_X_N8N_API_KEY'] ?? '') !== 'good-key') {
        http_response_code(401);
        echo '{"message":"unauthorized"}';

        return;
    }
    echo '{"data":[{"id":"1","name":"Invoices"},{"id":"2","name":"Mail"},{"id":"3","name":"Backup"}],"nextCursor":null}';

    return;
}

// --- the registry: GET /v2/<repository>/manifests/<tag> ---
if (preg_match('#^/v2/(.+)/manifests/([^/]+)$#', $path, $m) === 1) {
    if (isset($state['registryStatus'])) {
        http_response_code((int) $state['registryStatus']);

        return;
    }
    $name = (string) preg_replace('#^library/#', '', $m[1]) . ':' . $m[2];
    if (!isset($state['registry'][$name])) {
        http_response_code(404);
        header('Content-Type: application/json');
        echo '{"errors":[{"code":"MANIFEST_UNKNOWN"}]}';

        return;
    }
    header('Content-Type: application/vnd.docker.distribution.manifest.v2+json');
    echo $state['registry'][$name];

    return;
}

header('Content-Type: application/json');

if (str_starts_with($path, '/nomodels/')) {
    echo '{"hello": "world"}';

    return;
}

if ($path === '/api/version') {
    echo '{"version": "0.0.0-fake"}';

    return;
}

if ($path === '/api/tags') {
    echo json_encode(['models' => $state['models']]);

    return;
}

if ($path === '/api/pull' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = json_decode((string) file_get_contents('php://input'), true);
    $name = $normalize((string) ($body['name'] ?? ''));
    $stream = ($body['stream'] ?? true) !== false;
    $delayMs = (int) ($state['pullDelayMs'] ?? 0);

    $exists = in_array($name, array_map($normalize, $state['catalog'] ?? []), true);

    if ($stream) {
        header('Content-Type: application/x-ndjson');
        $emit = static function (array $line): void {
            echo json_encode($line) . "\n";
            @ob_flush();
            flush();
        };

        $emit(['status' => 'pulling manifest']);
        if (!$exists) {
            $emit(['error' => 'pull model manifest: file does not exist']);

            return;
        }
        $layers = 4;
        for ($i = 1; $i <= $layers; $i++) {
            usleep((int) ($delayMs * 1000 / $layers));
            $emit(['status' => 'pulling aaaa', 'digest' => 'sha256:aaaa', 'total' => 1000, 'completed' => (int) (1000 * $i / $layers)]);
            if (!empty($state['pullAbort']) && $i === 2) {
                return; // connection ends without "success"
            }
        }
        $emit(['status' => 'verifying sha256 digest']);
        $emit(['status' => 'writing manifest']);
        $emit(['status' => 'success']);
    } else {
        usleep($delayMs * 1000);
        if (!$exists) {
            http_response_code(404);
            echo json_encode(['error' => 'pull model manifest: file does not exist']);

            return;
        }
        echo '{"status": "success"}';
    }

    // the model is now (at its newest) on the instance
    $state = json_decode((string) file_get_contents($stateFile), true);
    $state['pulls'][] = $name;
    $digest = $state['newDigests'][$name] ?? (isset($state['registry'][$name]) ? hash('sha256', $state['registry'][$name]) : null);
    $found = false;
    foreach ($state['models'] as $i => $model) {
        if ($normalize($model['name']) === $name) {
            $found = true;
            if ($digest !== null) {
                $state['models'][$i]['digest'] = $digest;
            }
        }
    }
    if (!$found) {
        $state['models'][] = ['name' => $name, 'digest' => $digest ?? 'sha-new', 'size' => 1000];
    }
    file_put_contents($stateFile, json_encode($state), LOCK_EX);

    return;
}

http_response_code(404);
echo json_encode(['error' => 'not found']);
