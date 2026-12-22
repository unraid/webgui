<?php
/**
 * Normalize the request path before public route and filesystem checks.
 */
function getRequestUriPath(): string {
  $requestUri = $_SERVER['REQUEST_URI'] ?? '/';
  if (!is_string($requestUri) || $requestUri === '' || $requestUri[0] !== '/') return '';

  // REQUEST_URI is a request target, not a URL with an optional authority.
  $path = substr($requestUri, 0, strcspn($requestUri, '?#'));
  if (preg_match('/%(?![0-9a-fA-F]{2})/', $path)) return '';
  $path = rawurldecode($path);
  if (preg_match('/[\x00-\x1F\x7F]/', $path) || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $path)) return '';

  return preg_replace('#/+#', '/', $path);
}

$consoleAuth = ($_SERVER['WEBGUI_CONSOLE_AUTH'] ?? '') === '1';

// only start the session if a session cookie exists
if (isset($_COOKIE[session_name()])) {
  session_start();
  // authorized?
  if (isset($_SESSION["unraid_login"])) {
    if (time() - $_SESSION['unraid_login'] > 300) {
      $_SESSION['unraid_login'] = time();
    }
    session_write_close();
    if ($consoleAuth && !wsproxy_port_is_allowed($_SERVER['WEBGUI_CONSOLE_PORT'] ?? '')) {
      http_response_code(403);
    } else {
      http_response_code(200);
    }
    exit;
  }
  session_write_close();
}

if ($consoleAuth) {
  http_response_code(401);
  exit;
}

function isPathInDocroot(string $realPath, string $docroot): bool {
  return $realPath === $docroot || str_starts_with($realPath, $docroot . '/');
}

function getCanonicalRequestUri(string $docroot): string {
  $requestUri = getRequestUriPath();

  $realRequestPath = realpath($docroot . '/' . ltrim($requestUri, '/'));
  if (!is_string($realRequestPath) || !isPathInDocroot($realRequestPath, $docroot)) {
    return '';
  }

  $canonicalRequestUri = substr($realRequestPath, strlen($docroot));
  return $canonicalRequestUri === '' ? '/' : $canonicalRequestUri;
}

function isWebComponentsRequest(string $requestUri): bool {
  $webComponentsDirectory = '/plugins/dynamix.my.servers/unraid-components';
  return $requestUri === $webComponentsDirectory || str_starts_with($requestUri, $webComponentsDirectory . '/');
}

/**
 * Extract allowed VNC WebSocket and SPICE graphics ports from domain XML.
 */
function wsproxy_ports_from_xml(string $xml): array {
  $domain = new DOMDocument();
  if ($xml === '' || !@$domain->loadXML($xml, LIBXML_NONET) || $domain->doctype !== null
      || !$domain->documentElement->hasAttribute('id')) {
    return [];
  }

  $ports = [];
  $xpath = new DOMXPath($domain);
  foreach ($xpath->query('/domain/devices/graphics') as $graphics) {
    $portAttribute = match ($graphics->getAttribute('type')) {
      'vnc' => 'websocket',
      'spice' => 'port',
      default => null,
    };
    if ($portAttribute === null) {
      continue;
    }

    // Nginx connects over IPv4 loopback, so only choose a TCP listener that covers it.
    $listen = $xpath->query('listen', $graphics)->item(0);
    $address = $listen ? $listen->getAttribute('address') : $graphics->getAttribute('listen');
    if (($listen && $listen->getAttribute('type') !== 'address') || !in_array($address, ['0.0.0.0', '127.0.0.1'], true)) {
      continue;
    }

    $port = filter_var($graphics->getAttribute($portAttribute), FILTER_VALIDATE_INT, ['options' => [
      'min_range' => $portAttribute === 'websocket' ? 5700 : 5900,
      'max_range' => $portAttribute === 'websocket' ? 5899 : 5999,
    ]]);
    if ($port !== false) {
      $ports[$port] = true;
    }
  }

  return array_map('intval', array_keys($ports));
}

/**
 * Return allowed console ports exposed by currently running domains.
 */
function wsproxy_active_ports(): array {
  // Read live domains so auto-assigned ports and stopped VMs are not accepted.
  $virsh = trim((string)@shell_exec('command -v virsh 2>/dev/null'));
  if ($virsh === '') {
    return [];
  }

  $domainList = @shell_exec(escapeshellarg($virsh) . ' list --uuid 2>/dev/null');
  if (!is_string($domainList)) {
    return [];
  }

  $ports = [];
  foreach (preg_split('/\R/', trim($domainList)) as $uuid) {
    if (!preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/i', $uuid)) {
      continue;
    }

    $xml = @shell_exec(escapeshellarg($virsh) . ' dumpxml ' . escapeshellarg($uuid) . ' 2>/dev/null');
    if (!is_string($xml)) {
      continue;
    }

    foreach (wsproxy_ports_from_xml($xml) as $port) {
      $ports[$port] = true;
    }
  }

  return array_map('intval', array_keys($ports));
}

/**
 * Check that a proxy request targets an allowed port on a running VM.
 */
function wsproxy_port_is_allowed(string $port): bool {
  if (!preg_match('/\A[1-9][0-9]{3,4}\z/', $port)) {
    return false;
  }

  $port = (int)$port;
  return $port >= 5700 && $port <= 5999 && in_array($port, wsproxy_active_ports(), true);
}

function getAllowedExternalPublicAssetTargets(): array {
  return [
    '/webGui/images/case-model.png' => '/boot/config/plugins/dynamix/case-model.png',
  ];
}

function isAllowedPublicAssetRequest(string $requestUri, string $docroot, array $arrWhitelist): bool {
  if (!in_array($requestUri, $arrWhitelist, true)) {
    return false;
  }

  $realRequestPath = realpath($docroot . '/' . ltrim($requestUri, '/'));
  if (is_string($realRequestPath) && isPathInDocroot($realRequestPath, $docroot)) {
    return true;
  }

  $allowedExternalTargets = getAllowedExternalPublicAssetTargets();
  return isset($allowedExternalTargets[$requestUri]) &&
    $realRequestPath === $allowedExternalTargets[$requestUri];
}

// Base whitelist of files
$arrWhitelist = [
  '/webGui/styles/clear-sans-bold-italic.eot',
  '/webGui/styles/clear-sans-bold-italic.woff',
  '/webGui/styles/clear-sans-bold-italic.ttf',
  '/webGui/styles/clear-sans-bold-italic.svg',
  '/webGui/styles/clear-sans-bold.eot',
  '/webGui/styles/clear-sans-bold.woff',
  '/webGui/styles/clear-sans-bold.ttf',
  '/webGui/styles/clear-sans-bold.svg',
  '/webGui/styles/clear-sans-italic.eot',
  '/webGui/styles/clear-sans-italic.woff',
  '/webGui/styles/clear-sans-italic.ttf',
  '/webGui/styles/clear-sans-italic.svg',
  '/webGui/styles/clear-sans.eot',
  '/webGui/styles/clear-sans.woff',
  '/webGui/styles/clear-sans.ttf',
  '/webGui/styles/clear-sans.svg',
  '/webGui/styles/default-cases.css',
  '/webGui/styles/font-cases.eot',
  '/webGui/styles/font-cases.woff',
  '/webGui/styles/font-cases.ttf',
  '/webGui/styles/font-cases.svg',
  '/webGui/images/case-model.png',
  '/webGui/images/green-on.png',
  '/webGui/images/red-on.png',
  '/webGui/images/yellow-on.png',
  '/webGui/images/UN-logotype-gradient.svg',
  '/apple-touch-icon.png',
  '/favicon-96x96.png',
  '/favicon.ico',
  '/favicon.svg',
  '/web-app-manifest-192x192.png',
  '/web-app-manifest-512x512.png',
  '/manifest.json'
];

// Use canonical filesystem path checks against the trusted docroot.
$docroot = '/usr/local/emhttp';
$requestUri = getRequestUriPath();
$canonicalRequestUri = getCanonicalRequestUri($docroot);

// Allow explicit public assets with strict target checks.
if (isAllowedPublicAssetRequest($requestUri, $docroot, $arrWhitelist)) {
  http_response_code(200);
  exit;
}

// Allow canonical requests under unraid-components.
if (
  $canonicalRequestUri !== '' &&
  isWebComponentsRequest($canonicalRequestUri)
) {
  // authorized
  http_response_code(200);
} else {
  // non-authorized
  //error_log(print_r($_SERVER, true));
  http_response_code(401);
}
exit;
