<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
use APP\plugins\generic\studioIntegration\classes\Core\JatsArticleImages;
use APP\plugins\generic\studioIntegration\classes\Core\StaticSvgDocument;
$fixtures = json_decode(file_get_contents(__DIR__ . '/fixtures/omi-svg-static-v1.json'), true, 64, JSON_THROW_ON_ERROR);
$template = 'https://journal.example/index.php/e/omiIntegration/jatsImage/12/13/OMI_IMAGE_SHA256';
$make = static function (string $bytes, string $mime = 'image/svg+xml') use ($template): array {
    $hash = hash('sha256', $bytes);
    $image = ['sha256' => $hash, 'fileName' => 'Ábra.svg', 'mediaType' => $mime, 'contentBase64' => base64_encode($bytes)];
    $xml = '<article xmlns:xlink="http://www.w3.org/1999/xlink"><body><fig><graphic mimetype="image" mime-subtype="' . substr($mime, 6) . '" xlink:href="' . str_replace('OMI_IMAGE_SHA256', $hash, $template) . '"/></fig></body></article>';
    return [$xml, [$image]];
};
$count = 0;
foreach ([$make($fixtures['cases'][0]['svg']), $make(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC'), 'image/png')] as [$xml, $items]) {
    $checked = JatsArticleImages::verify($xml, $items, $template);
    $image = $checked[$items[0]['sha256']];
    if ($image['bytes'] !== base64_decode($items[0]['contentBase64']) || $image['mediaType'] !== $items[0]['mediaType']) throw new LogicException('Image bytes were rewritten or mistyped');
    $count++;
}
$cap = JatsArticleImages::capability();
$expectedCapability = json_decode(file_get_contents(__DIR__ . '/fixtures/omi-jats-images-1.json'), true, 64, JSON_THROW_ON_ERROR);
if ($cap !== $expectedCapability) {
    throw new LogicException('JATS image capability differs from the pinned OMI contract');
}
if ($cap['protocol'] !== 'omi-jats-images/1' || $cap['svg']['profile'] !== StaticSvgDocument::PROFILE ||
    $cap['svg']['maxBytes'] !== 4194304 || $cap['maxBytes'] !== 25165824 || $cap['maxImages'] !== 100 ||
    !in_array('image/svg+xml', $cap['mediaTypes'], true) || !in_array('image/png', $cap['mediaTypes'], true)) throw new LogicException('Capability drift');
$count++;
$base = $make($fixtures['cases'][1]['svg']);
$badCases = [];
foreach ([
    'digest' => static function (&$xml, &$items) { $items[0]['sha256'] = str_repeat('a', 64); },
    'base64-whitespace' => static function (&$xml, &$items) { $items[0]['contentBase64'] .= "\n"; },
    'bytes' => static function (&$xml, &$items) { $items[0]['contentBase64'] = base64_encode('<svg/>'); },
    'mime' => static function (&$xml, &$items) { $items[0]['mediaType'] = 'image/png'; },
    'name-traversal' => static function (&$xml, &$items) { $items[0]['fileName'] = '../a.svg'; },
    'name-backslash' => static function (&$xml, &$items) { $items[0]['fileName'] = 'dir\\a.svg'; },
    'name-control' => static function (&$xml, &$items) { $items[0]['fileName'] = "a\x7f.svg"; },
    'duplicate' => static function (&$xml, &$items) { $items[] = $items[0]; },
    'missing' => static function (&$xml, &$items) { $items = []; },
    'unreferenced' => static function (&$xml, &$items) { $xml = '<article/>'; },
    'foreign-publication' => static function (&$xml, &$items) { $xml = str_replace('/12/13/', '/12/99/', $xml); },
    'foreign-encoded-publication' => static function (&$xml, &$items) { $xml = str_replace('/jatsImage/12/13/', '/j%61tsImage/12/99/', $xml); },
    'metadata-mime' => static function (&$xml, &$items) { $xml = str_replace('mime-subtype="svg+xml"', 'mime-subtype="png"', $xml); },
    'invalid-media-type' => static function (&$xml, &$items) { $items[0]['mediaType'] = []; },
    'invalid-item' => static function (&$xml, &$items) { $items = ['image']; },
    'unknown-field' => static function (&$xml, &$items) { $items[0]['url'] = 'https://example.invalid'; },
    'too-many' => static function (&$xml, &$items) { $items = array_fill(0, 101, $items[0]); },
    'xml-entity' => static function (&$xml, &$items) { $xml = '<!DOCTYPE article [<!ENTITY x SYSTEM "file:///etc/passwd">]>' . $xml; },
] as $name => $change) {
    [$xml, $items] = $base;
    $change($xml, $items);
    $badCases[$name] = [$xml, $items];
}
foreach ($fixtures['cases'] as $fixture) if (!$fixture['accepted']) $badCases['svg-' . $fixture['id']] = $make($fixture['svg']);
foreach ($badCases as $name => [$xml, $items]) {
    try { JatsArticleImages::verify($xml, $items, $template); throw new LogicException('Invalid transfer admitted: ' . $name); }
    catch (InvalidArgumentException) { $count++; }
}
$unsafe = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1" onload="alert(1)"/>';
if (hash('sha256', $unsafe) === $base[1][0]['sha256']) throw new LogicException('Broken fixture');
echo "JATS image capability, integrity, binding and admission: {$count} checks passed.\n";
