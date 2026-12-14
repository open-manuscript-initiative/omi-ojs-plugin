<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
use APP\plugins\generic\studioIntegration\classes\Core\StaticSvgDocument;
$fixtures = json_decode(file_get_contents(__DIR__ . '/fixtures/omi-svg-static-v1.json'), true, 64, JSON_THROW_ON_ERROR);
$count = 0;
foreach ($fixtures['cases'] as $fixture) {
    try {
        $result = StaticSvgDocument::validate($fixture['svg']);
        if (!$fixture['accepted']) throw new LogicException('Unsafe/unsupported fixture was admitted: ' . $fixture['id']);
        if ($result['width'] <= 0 || $result['height'] <= 0) throw new LogicException('Missing valid dimensions');
    } catch (InvalidArgumentException $error) {
        if ($fixture['accepted']) throw new RuntimeException('Valid fixture was rejected: ' . $fixture['id'] . ' ' . $error->getMessage(), 0, $error);
    }
    $count++;
}
$previous = libxml_use_internal_errors(true);
(new DOMDocument())->loadXML('<broken>');
StaticSvgDocument::validate($fixtures['cases'][0]['svg']);
libxml_clear_errors();
libxml_use_internal_errors($previous);
$count++;
$root = '<svg xmlns="http://www.w3.org/2000/svg" width="20" height="20">';
foreach ([
    'invalid-utf8' => $root . "<text>\xff</text></svg>",
    'utf16-nul' => "\xff\xfe" . implode("\0", str_split($root . '</svg>')) . "\0",
    'too-large' => $root . '<!--' . str_repeat('x', StaticSvgDocument::MAX_BYTES) . '--></svg>',
    'too-deep' => $root . str_repeat('<g>', 49) . str_repeat('</g>', 49) . '</svg>',
    'too-many-nodes' => $root . str_repeat('<rect/>', 16384) . '</svg>',
    'too-much-geometry' => $root . '<path d="M0 0' . str_repeat(' L1 1', 40000) . '"/></svg>',
    'too-many-path-commands' => $root . '<path d="M0 0' . str_repeat('Z', 100001) . '"/></svg>',
    'too-much-text' => $root . '<text>' . str_repeat('x', 65537) . '</text></svg>',
] as $name => $bytes) {
    try { StaticSvgDocument::validate($bytes); throw new LogicException('Bound exceeded: ' . $name); }
    catch (InvalidArgumentException) { $count++; }
}
echo "Static SVG profile: {$count} admission and resource tests passed.\n";
