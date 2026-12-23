<?php

declare(strict_types=1);

function pageDiagnostic(string $code, string $message, int $start, int $end, string $severity = 'error'): array
{
    return ['code' => $code, 'message' => $message, 'start' => $start, 'end' => $end, 'severity' => $severity];
}

/** Return the byte range of a one-based line and omit its newline. */
function pageLineRange(string $source, int $line): array
{
    $start = 0;
    for ($i = 1; $i < $line && ($newline = strpos($source, "\n", $start)) !== false; $i++) {
        $start = $newline + 1;
    }
    $end = strpos($source, "\n", $start);
    return [$start, $end === false ? strlen($source) : $end];
}

/** Lint the mixed body with the PHP compiler, without evaluating the template. */
function lintPageBody(string $body, int $bodyStart): ?array
{
    if (!str_contains($body, '<?')) {
        return null;
    }
    $output = tmpfile();
    if ($output === false) {
        throw new RuntimeException('Unable to create a PHP lint output file.');
    }
    try {
        // Some developer PHP builds expose gettext's _() alias. Unraid defines its own.
        $command = [PHP_BINARY, '-n', '-d', 'short_open_tag=1', '-d', 'disable_functions=_', '-l'];
        $process = proc_open($command, [['pipe', 'r'], $output, $output], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start the PHP compiler.');
        }
        fwrite($pipes[0], $body);
        fclose($pipes[0]);
        if (proc_close($process) === 0) {
            return null;
        }
        rewind($output);
        $message = stream_get_contents($output);
        if (!preg_match('/^(?:PHP )?((?:Parse|Fatal) error:.*?) in Standard input code on line (\d+)/m', $message, $match)) {
            throw new RuntimeException('PHP lint failed: '.trim($message));
        }
        [$start, $end] = pageLineRange($body, (int) $match[2]);
        return pageDiagnostic('php-syntax', $match[1], $bodyStart + $start, $bodyStart + $end);
    } finally {
        fclose($output);
    }
}

/** Return complete PHP islands with the delimiters kept outside the editable range. */
function pagePhpSections(string $body, int $offset): array
{
    $sections = [];
    $section = null;
    foreach (token_get_all($body) as $token) {
        [$kind, $text] = is_array($token) ? $token : [null, $token];
        $end = $offset + strlen($text);
        if ($kind === T_OPEN_TAG || $kind === T_OPEN_TAG_WITH_ECHO) {
            $section = ['start' => $offset, 'codeStart' => $end, 'open' => $text];
        } elseif ($kind === T_CLOSE_TAG && $section !== null) {
            $sections[] = $section + ['codeEnd' => $offset, 'end' => $end, 'close' => $text];
            $section = null;
        }
        $offset = $end;
    }
    if ($section !== null) {
        $sections[] = $section + ['codeEnd' => $offset, 'end' => $offset, 'close' => ''];
    }
    return $sections;
}

/** Ignore spacing between PHP tokens, while keeping all literal and comment text. */
function pagePhpTokenFingerprint(string $body): string
{
    $hash = hash_init('sha256');
    foreach (token_get_all($body) as $token) {
        if (is_array($token)) {
            if (in_array($token[0], [T_WHITESPACE, T_INLINE_HTML], true)) {
                continue;
            }
            $token = [$token[0], $token[1]];
        }
        hash_update($hash, serialize($token));
    }
    return hash_final($hash);
}

/** Parse Unraid page directives and return UTF-8 byte offsets into the source. */
function parsePage(string $source, bool $includeSections): array
{
    // Match PageBuilder's exact separator. Menu-only files consist of metadata.
    $separator = strpos($source, "\n---\n");
    $header = $separator === false ? $source : substr($source, 0, $separator);
    $bodyStart = $separator === false ? null : $separator + strlen("\n---\n");

    // parse_ini_string silently drops bare lines. Check their shape first.
    // Quoted INI values can span multiple lines.
    $entry = <<<'REGEX'
~\G\h*(?:
    [;\#][^\n]*
    | (?<key>[A-Za-z_][\w.-]*)\h*=\h*(?<value>"(?:\\.|[^"\\])*"[^\n]*|'[^']*'[^\n]*|[^"'\h\n][^\n]*)?
)?\h*(?:\r?\n|\z)~x
REGEX;
    $directives = [];
    $byName = [];
    $diagnostics = [];
    $malformed = false;
    $metadata = [];
    $offset = 0;
    while ($offset < strlen($header)) {
        if (!preg_match($entry, $header, $match, PREG_OFFSET_CAPTURE, $offset) || $match[0][0] === '') {
            $newline = strpos($header, "\n", $offset);
            $end = $newline === false ? strlen($header) : $newline;
            $diagnostics[] = pageDiagnostic(
                'malformed-directive',
                'Expected an INI assignment or a line containing only --- before the page body.',
                $offset,
                $end,
            );
            $malformed = true;
            if (preg_match('/^\h*(?:<|---)/', substr($header, $offset, $end - $offset))) {
                break;
            }
            $offset = $end + 1;
            continue;
        }

        $end = $offset + strlen($match[0][0]);
        if (isset($match['key'])) {
            [$name, $start] = $match['key'];
            $keyEnd = $start + strlen($name);
            $directiveEnd = $offset + strlen(rtrim($match[0][0], "\r\n"));
            $valueStart = $match['value'][1] ?? $directiveEnd;
            if (isset($byName[$name])) {
                $diagnostics[] = pageDiagnostic('duplicate-directive', "The last $name directive is used.", $start, $keyEnd, 'warning');
            }
            $directive = ['name' => $name, 'start' => $start, 'keyEnd' => $keyEnd, 'end' => $directiveEnd, 'valueStart' => $valueStart];
            $directives[] = $directive;
            $byName[$name] = $directive;
        }
        $offset = $end;
    }

    if (!$malformed) {
        $warning = '';
        set_error_handler(static function ($severity, $message) use (&$warning) {
            $warning = trim($message);
        });
        try {
            $metadata = parse_ini_string($header);
        } finally {
            restore_error_handler();
        }
        if (!$metadata) {
            preg_match('/on line (\d+)/', $warning, $match);
            [$start, $end] = pageLineRange($header, (int) ($match[1] ?? 1));
            $diagnostics[] = pageDiagnostic('invalid-ini', $warning ?: 'Page header has no metadata.', $start, $end);
        } elseif (isset($metadata['Cond'])) {
            try {
                token_get_all('<?php $enabled = '.$metadata['Cond'].';', TOKEN_PARSE);
            } catch (ParseError $error) {
                $condition = $byName['Cond'];
                $diagnostics[] = pageDiagnostic('invalid-condition', 'Invalid Cond expression: '.$error->getMessage(), $condition['valueStart'], $condition['end']);
            }
        }
    }

    if ($bodyStart !== null && ($issue = lintPageBody(substr($source, $bodyStart), $bodyStart))) {
        $diagnostics[] = $issue;
    }

    $result = ['directives' => $directives, 'bodyStart' => $bodyStart, 'diagnostics' => $diagnostics];
    if ($includeSections) {
        $body = $bodyStart === null ? '' : substr($source, $bodyStart);
        $result['phpSections'] = pagePhpSections($body, $bodyStart ?? 0);
        $result['phpTokenFingerprint'] = pagePhpTokenFingerprint($body);
        if (stripos($body, '<script') !== false && (empty($metadata['Markdown']) || $metadata['Markdown'] === 'true')) {
            // Follow the layout's Markdown step without evaluating the page or its PHP.
            require_once __DIR__.'/../../emhttp/webGui/include/MarkdownExtra.inc.php';
            $html = Markdown($body);
            foreach (array_reverse(pagePhpSections($html, 0)) as $section) {
                $length = $section['end'] - $section['start'];
                $masked = preg_replace('/[^\r\n]/', ' ', substr($html, $section['start'], $length));
                $html = substr_replace($html, $masked, $section['start'], $length);
            }
            $result['markdownHtml'] = $html;
        }
    }
    return $result;
}

echo json_encode(parsePage(stream_get_contents(STDIN), in_array('--sections', $argv, true)), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
