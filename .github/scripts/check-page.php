<?php

// PageBuilder splits on this exact LF-delimited separator. Menu entries can
// consist of a header alone, and some generated pages use the .page- suffix.
$source = stream_get_contents(STDIN);
[$header] = explode("\n---\n", $source, 2);

// PHP's INI parser silently drops bare lines. Check the header shape first so
// a missing separator or malformed directive does not silently hide a body.
$entry = <<<'REGEX'
~\G\h*(?:
    [;\#][^\n]*
    | (?<key>[A-Za-z_][\w.-]*)\h*=\h*(?:"(?:\\.|[^"\\])*"[^\n]*|[^"\n][^\n]*)?
)?\h*(?:\r?\n|\z)~x
REGEX;
$lines = [];
$offset = 0;
$line = 1;
while ($offset < strlen($header)) {
    if (!preg_match($entry, $header, $match, 0, $offset) || $match[0] === '') {
        echo json_encode([['line' => $line, 'message' => 'Expected an INI assignment or a line containing only --- before the page body.']]);
        exit;
    }
    if (!empty($match['key'])) {
        $lines[$match['key']] = $line;
    }
    $line += substr_count($match[0], "\n");
    $offset += strlen($match[0]);
}

$parseWarning = '';
set_error_handler(static function ($severity, $message) use (&$parseWarning) {
    $parseWarning = trim($message);
});
$page = parse_ini_string($header);
restore_error_handler();

$issues = [];
if (!$page) {
    preg_match('/on line (\d+)/', $parseWarning, $match);
    $issues[] = ['line' => (int) ($match[1] ?? 1), 'message' => $parseWarning ?: 'Page header has no metadata.'];
} elseif (isset($page['Cond'])) {
    try {
        // Parse the condition as PHP, without loading or executing the page.
        token_get_all('<?php $enabled = '.$page['Cond'].';', TOKEN_PARSE);
    } catch (ParseError $error) {
        $issues[] = ['line' => $lines['Cond'], 'message' => 'Invalid Cond expression: '.$error->getMessage()];
    }
}

echo json_encode($issues, JSON_INVALID_UTF8_SUBSTITUTE);
