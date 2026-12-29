<?php
/* Copyright 2005-2023, Lime Technology
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License version 2,
 * as published by the Free Software Foundation.
 *
 * The above copyright notice and this permission notice shall be included in
 * all copies or substantial portions of the Software.
 */

$docroot = ($_SERVER['DOCUMENT_ROOT'] ?: '/usr/local/emhttp');
require_once "$docroot/webGui/include/Helpers.php";
require_once "$docroot/webGui/include/Translations.php";

class KeyInstaller
{
    private $isGetRequest;
    private $getHasUrlParam;

    public function __construct()
    {
        $this->isGetRequest = !empty($_SERVER) && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'GET';
        $this->getHasUrlParam = $_GET !== null && !empty($_GET) && isset($_GET['url']);

        if ($this->isGetRequest && $this->getHasUrlParam) {
            $this->installKey();
        }
    }

    /**
     * @param int $httpcode https://developer.mozilla.org/en-US/docs/Web/HTTP/Status
     * @param string|array $result - strings are assumed to be encoded JSON. Arrays will be encoded to JSON.
     */
    private function responseComplete($httpcode, $result): string
    {
        $mutatedResult = is_array($result) ? json_encode($result) : $result;

        if ($this->isGetRequest && $this->getHasUrlParam) { // return JSON to the caller
            header('Content-Type: application/json');
            http_response_code($httpcode);
            exit((string)$mutatedResult);
        } else { // return the result to the caller
            return $mutatedResult;
        }
    }

    private function writeKey(string $url, string $keyFile): array
    {
        $directory = realpath('/boot/config');
        if (!$directory) {
            return [500, ['error' => _('Could not locate the key file directory')]];
        }
        $keyPath = "$directory/$keyFile";
        $lock = @fopen('/var/lock/unraid-key-install.lock', 'c');
        if (!$lock) {
            return [500, ['error' => _('Could not lock key installation')]];
        }
        $staged = $backup = false;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                return [409, ['error' => _('Another key installation is running')]];
            }
            $staged = tempnam($directory, '.key-install-');
            if (!$staged || dirname($staged) !== $directory) {
                return [500, ['error' => _('Could not stage the key file')]];
            }
            exec('/usr/bin/wget -q -O '.escapeshellarg($staged).' '.escapeshellarg($url), $output, $status);
            clearstatcache(true, $staged);
            if ($status !== 0 || !filesize($staged)) {
                return [406, ['error' => _('Could not download the key file')]];
            }
            if (is_file($keyPath)) {
                $backup = tempnam($directory, '.key-backup-');
                if (!$backup || dirname($backup) !== $directory || !copy($keyPath, $backup)) {
                    return [500, ['error' => _('Could not back up the installed key')]];
                }
            }
            if (!rename($staged, $keyPath)) {
                return [500, ['error' => _('Could not install the key file')]];
            }
            $staged = false;
            $status = 1;
            exec('emcmd '.escapeshellarg('checkRegistration=Apply'), $output, $status);
            if ($status !== 0) {
                $restored = $backup ? rename($backup, $keyPath) : unlink($keyPath);
                if (!$restored) {
                    if ($backup) {
                        error_log('Key installation rollback needs the backup at '.$backup);
                        $backup = false;
                    }
                    return [500, ['error' => _('Could not restore the previous key state')]];
                }
                $backup = false;
                exec('emcmd '.escapeshellarg('checkRegistration=Apply'), $output, $status);
                return [500, ['error' => _('Could not reload registration for the new key')]];
            }
            return [200, ['status' => 'success', 'message' => _('Key installed')]];
        } finally {
            if ($staged) @unlink($staged);
            if ($backup) @unlink($backup);
            fclose($lock);
        }
    }

    public function installKey($keyUrl = null): string
    {
        try {
            $url = unscript($keyUrl ?? _var($_GET, 'url'));
            $host = parse_url($url)['host'] ?? '';

            if (!function_exists('_')) {
                function _($text) {return $text;}
            }

            $keyFile = basename(parse_url($url, PHP_URL_PATH) ?? '');
            if (!in_array($host, ['keys.lime-technology.com', 'lime-technology.com'], true) ||
                !preg_match('/\.(?:un)?key$/iD', $keyFile)) {
                return $this->responseComplete(406, ['error' => _('Bad or missing key file')]);
            }
            return $this->responseComplete(...$this->writeKey($url, $keyFile));
        } catch (Exception $e) {
            return $this->responseComplete(500, ['error' => _('Key installation failed')]);
        }
    }
}

$isGetRequest = !empty($_SERVER) && isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'GET';
$getHasUrlParam = $_GET !== null && !empty($_GET) && isset($_GET['url']);

if ($isGetRequest && $getHasUrlParam) {
    $keyInstaller = new KeyInstaller();
    $keyInstaller->installKey();
}
