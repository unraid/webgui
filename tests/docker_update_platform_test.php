#!/usr/bin/env php
<?php
declare(strict_types=1);

namespace DockerUpdatePlatformTest;

// Load the real update class without DockerClient.php's Unraid startup actions.
$source = file_get_contents(dirname(__DIR__).'/emhttp/plugins/dynamix.docker.manager/include/DockerClient.php');
$start = strpos($source, 'class DockerUpdate{');
$end = strpos($source, 'class DockerClient {', $start);
if ($start === false || $end === false) throw new \RuntimeException('DockerUpdate class not found');
eval('namespace '.__NAMESPACE__.'; '.substr($source, $start, $end - $start));

$dockerManPaths = ['update-status' => 'unraid-update-status.json'];

class DockerUtil {
  public static function parseImageTag($image) { return []; }
  public static function ensureImageTag($image) { return $image; }
  public static function loadJSON($path) { return $GLOBALS['statusFile']; }
  public static function saveJSON($path, $content) { $GLOBALS['statusFile'] = $content; return true; }
}

// Docker's answers about the local image, and the registry's address for the tag.
class DockerClient {
  public function getRegistryAuth($image, $authRegistry = null) {
    return ['apiUrl' => 'https://registry.example/v2/', 'repository' => 'library/', 'imageName' => 'test', 'imageTag' => 'latest',
      'username' => '', 'password' => ''];
  }
  public function getDockerJSON($url) {
    same('/images/test:latest/json', $url, 'Only the checked image is inspected');
    return $GLOBALS['inspect'];
  }
}

// Replace only the transport boundary: the registry answers by method, address and authorization.
function getCurlHandle($url, $method = 'GET') {
  return (object)['url' => $url, 'method' => $method, 'options' => [], 'error' => 0];
}
function curl_setopt($handle, $option, $value) { $handle->options[$option] = $value; return true; }
function curl_getinfo($handle, $option) { return $handle->url; }
function curl_errno($handle) { return $handle->error; }
function curl_exec($handle) {
  $GLOBALS['requests'][] = "$handle->method $handle->url";
  $manifests = 'https://registry.example/v2/library/test/manifests/';
  if (str_starts_with($handle->url, 'https://tokens.example/token?')) return '{"token":"test-token"}';
  if (!in_array('Authorization: Bearer test-token', $handle->options[CURLOPT_HTTPHEADER] ?? [], true)) {
    return "HTTP/1.1 401 Unauthorized\r\nwww-authenticate: Bearer realm=\"https://tokens.example/token\",service=\"registry\",scope=\"repository:library/test:pull\"\r\n";
  }
  if ($handle->method === 'HEAD') {
    same($manifests.'latest', $handle->url, 'The tag is the only manifest asked for by HEAD');
    return "HTTP/1.1 200 OK\r\nDocker-Content-Digest: {$GLOBALS['remote']}\r\n";
  }
  $digest = substr($handle->url, strlen($manifests));
  if (in_array($digest, $GLOBALS['failing'], true)) { $handle->error = CURLE_COULDNT_CONNECT; return false; }
  return $GLOBALS['registry'][$digest] ?? '{"errors":[{"code":"MANIFEST_UNKNOWN"}]}';
}

function same($expected, $actual, $message) {
  if ($expected !== $actual) throw new \RuntimeException($message.'; actual: '.var_export($actual, true));
}

// put <json>: the registry holds this manifest; returns its digest
function put(array $manifest) {
  $bytes = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
  $digest = 'sha256:'.hash('sha256', $bytes);
  $GLOBALS['registry'][$digest] = $bytes;
  return $digest;
}
function image(string $config, array $annotations = []) {
  return put(['schemaVersion' => 2, 'mediaType' => 'application/vnd.oci.image.manifest.v1+json',
    'config' => ['mediaType' => 'application/vnd.oci.image.config.v1+json', 'digest' => $config, 'size' => 1], 'layers' => []]
    + ($annotations ? ['annotations' => $annotations] : []));
}
function index(array $entries) {
  return put(['schemaVersion' => 2, 'mediaType' => 'application/vnd.oci.image.index.v1+json', 'manifests' => array_map(
    fn($e) => ['mediaType' => 'application/vnd.oci.image.manifest.v1+json', 'digest' => $e[0], 'size' => 1, 'platform' => $e[1]], $entries)]);
}

// check: one update check of the image; returns what Unraid's Docker page reads (true up to date, false update ready)
// and the manifest GETs it made
function check() {
  $GLOBALS['requests'] = [];
  (new DockerUpdate())->reloadUpdateStatus('test:latest');
  return [(new DockerUpdate())->getUpdateStatus('test:latest'), array_values(array_filter($GLOBALS['requests'], fn($r) => str_starts_with($r, 'GET https://registry.')))];
}
function fresh(?string $remote, string $id = 'sha256:local-config', array $platform = ['Os' => 'linux', 'Architecture' => 'amd64']) {
  $GLOBALS['remote'] = $remote;
  $GLOBALS['inspect'] = ['Id' => $id, 'RepoDigests' => ['test@sha256:'.str_repeat('a', 64)]] + $platform;
  $GLOBALS['statusFile'] = [];
  $GLOBALS['failing'] = [];
}

$amd64 = ['os' => 'linux', 'architecture' => 'amd64'];
$arm64 = ['os' => 'linux', 'architecture' => 'arm64', 'variant' => 'v8'];
$attestation = ['os' => 'unknown', 'architecture' => 'unknown'];
$local = image('sha256:local-config');
$other = image('sha256:other-config');
$url = fn($digest) => "GET https://registry.example/v2/library/test/manifests/$digest";

// Only another platform was rebuilt: up to date, and the entry keeps the remote digest as local for every reader
$list = index([[image('sha256:attestation'), $attestation], [$other, $arm64], [$other, ['os' => 'windows', 'architecture' => 'amd64']],
  [$other, ['os' => 'linux', 'architecture' => '386']], [$local, $amd64]]);
fresh($list);
same([true, [$url($list), $url($local)]], check(), 'A list whose entry for this platform holds the local image is up to date');
$entry = ['local' => $list, 'remote' => $list, 'status' => 'true', 'image' => 'sha256:local-config', 'same' => true, 'digest' => 'sha256:'.str_repeat('a', 64)];
same($entry, $GLOBALS['statusFile']['test:latest'], 'The status file says up to date with equal digests, and keeps the image\'s own');
same([true, []], check(), 'The next check of the same digest and image sends no manifest GET');

// That image loses its repo digest: its answer still holds. Another image without one takes the tag: it does not inherit the answer
$GLOBALS['inspect']['RepoDigests'] = [];
same([true, []], check(), 'The same image without a repo digest stays up to date');
same($entry, $GLOBALS['statusFile']['test:latest'], 'The entry of the same image without a repo digest is unchanged');
$GLOBALS['inspect']['Id'] = 'sha256:built-config';
same([false, [$url($list), $url($local)]], check(), 'An image built under the tag is compared by its own Id');
same([false, []], check(), 'An image built under the tag stays an update without another manifest GET');

// This platform's image changed: an update, and the answer is kept too
$changed = index([[$local, $arm64], [$other, $amd64]]);
fresh($changed);
same([false, [$url($changed), $url($other)]], check(), 'A new image for this platform is an update');
same(['local' => 'sha256:'.str_repeat('a', 64), 'remote' => $changed, 'status' => 'false', 'image' => 'sha256:local-config', 'same' => false],
  $GLOBALS['statusFile']['test:latest'], 'The status file keeps the local digest for an update');
same([false, []], check(), 'A pending update sends no manifest GET again while nothing changed');
$GLOBALS['inspect']['Id'] = 'sha256:pulled-config';
same([false, [$url($changed), $url($other)]], check(), 'A different local image is checked again');

// The tag offers this platform nothing: an update, as before
$armOnly = index([[$local, $arm64]]);
fresh($armOnly);
same([false, [$url($armOnly)]], check(), 'A list without this platform is an update');
same([false, []], check(), 'A list without this platform sends no manifest GET again');

// An entry for a variant of this platform is not this server's image
$variants = index([[$other, $amd64 + ['variant' => 'v3']], [$local, $amd64]]);
fresh($variants);
same([true, [$url($variants), $url($local)]], check(), 'The entry without a variant is picked for an image without one');

// A single-platform tag is compared by its own config
$single = image('sha256:local-config', ['rebuilt' => 'yes']);
fresh($single);
same([true, [$url($single)]], check(), 'A re-pushed single-platform manifest with the same config is up to date');

// The registry does not answer, or answers bytes that are not the manifest asked for: an update, and nothing is kept
fresh($list);
$GLOBALS['failing'] = [$local];
same([false, [$url($list), $url($local)]], check(), 'A failed request leaves the update as it was');
same(false, isset($GLOBALS['statusFile']['test:latest']['same']), 'A failed request is not kept as an answer');
same([false, [$url($list), $url($local)]], check(), 'The check after a failed request sends the GETs again');
fresh($list);
$GLOBALS['registry'][$local] .= ' ';
same([false, [$url($list), $url($local)]], check(), 'Bytes that do not hash to the digest asked for are no manifest');
$GLOBALS['registry'][$local] = substr($GLOBALS['registry'][$local], 0, -1);

// A digest that is no sha256 digest is never put in a request
$GLOBALS['registry']['sha256:short'] = json_encode(['config' => ['digest' => 'sha256:local-config']]);
$bad = index([['sha256:short', $amd64]]);
fresh($bad);
same([false, [$url($bad)]], check(), 'An entry with a malformed digest is not asked for');
$bad = index([[$local."\n", $amd64]]);
fresh($bad);
same([false, [$url($bad)]], check(), 'An entry digest with a trailing newline is not asked for');

// Without a remote digest or the local image Id there is nothing to compare, and no manifest GET is sent
fresh(null);
same([null, []], check(), 'A failed tag lookup sends no manifest GET');
fresh($list, '');
same([false, []], check(), 'An image without an Id keeps the update and sends no manifest GET');

// Equal digests need no manifest GET, and an image with no repo digest and no earlier entry is not checked
fresh('sha256:'.str_repeat('a', 64));
same([true, []], check(), 'Equal digests are up to date without a manifest GET');
fresh($list);
$GLOBALS['inspect']['RepoDigests'] = [];
same([null, []], check(), 'An image without a repo digest or an earlier entry stays unknown');

echo "Docker update platform tests passed.\n";
