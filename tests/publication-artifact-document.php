<?php
require __DIR__ . '/../classes/Core/HtmlGalleyDocument.php';
require __DIR__ . '/../classes/Core/PublicationArtifactDocument.php';

use APP\plugins\generic\studioIntegration\classes\Core\PublicationArtifactDocument;

require __DIR__ . '/artifact-build-fixture.php';

function expectInvalid(callable $callback, string $message): void
{
    try {
        $callback();
        throw new RuntimeException($message);
    } catch (InvalidArgumentException $expected) {
    }
}

$html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Article</title><style>body{font-family:serif}</style></head><body><h1>Article</h1><p>Text</p></body></html>';
$htmlBuild = buildManifest('html', 'text/html;charset=utf-8', 'article.html', $html);
$htmlResult = PublicationArtifactDocument::validateTransfer(
    'html',
    'text/html;charset=utf-8',
    'article.html',
    base64_encode($html),
    $htmlBuild,
    'manuscript-1'
);
if ($htmlResult['sha256'] !== hash('sha256', $html) || !$htmlResult['buildId']) {
    throw new RuntimeException('HTML artifact provenance verification failed');
}

$jats = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
    . '<!DOCTYPE article SYSTEM "https://jats.nlm.nih.gov/articleauthoring/1.4/JATS-articleauthoring1-4-mathml3.dtd">' . "\n"
    . '<article dtd-version="1.4" xml:lang="en"><front><article-meta><title-group><article-title>Article</article-title></title-group></article-meta></front><body><p>Text</p></body></article>';
$jatsBuild = buildManifest('jats', 'application/xml', 'article.jats.xml', $jats);
PublicationArtifactDocument::validateTransfer(
    'jats',
    'application/xml',
    'article.jats.xml',
    base64_encode($jats),
    $jatsBuild,
    'manuscript-1'
);

$pdf = "%PDF-1.7\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n";
$pdfBuild = buildManifest('pdf-print', 'application/pdf', 'article.pdf', $pdf);
PublicationArtifactDocument::validateTransfer(
    'pdf-print',
    'application/pdf',
    'article.pdf',
    base64_encode($pdf),
    $pdfBuild,
    'manuscript-1'
);

$interactiveBuild = buildManifest('pdf-interactive', 'application/pdf', 'article-interactive.pdf', $pdf);
PublicationArtifactDocument::validateTransfer(
    'pdf-interactive',
    'application/pdf',
    'article-interactive.pdf',
    base64_encode($pdf),
    $interactiveBuild,
    'manuscript-1'
);

$tampered = $htmlBuild;
$tampered['output']['digest']['value'] = str_repeat('0', 64);
expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'html',
        'text/html;charset=utf-8',
        'article.html',
        base64_encode($html),
        $tampered,
        'manuscript-1'
    ),
    'Tampered artifact digest accepted'
);

$tamperedId = $htmlBuild;
$tamperedId['id'] = 'urn:omi:publication-build:sha256:' . str_repeat('f', 64);
expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'html',
        'text/html;charset=utf-8',
        'article.html',
        base64_encode($html),
        $tamperedId,
        'manuscript-1'
    ),
    'Tampered build id accepted'
);

expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'html',
        'text/html;charset=utf-8',
        'article.html',
        base64_encode(str_replace('<p>Text</p>', '<p>Changed</p>', $html)),
        $htmlBuild,
        'manuscript-1'
    ),
    'Changed artifact bytes accepted'
);

expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'html',
        'application/xml',
        'article.html',
        base64_encode($html),
        $htmlBuild,
        'manuscript-1'
    ),
    'Media-type mismatch accepted'
);

expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'html',
        'text/html',
        '../article.html',
        base64_encode($html),
        $htmlBuild,
        'manuscript-1'
    ),
    'Unsafe filename accepted'
);

$unsafeJats = str_replace(
    '<!DOCTYPE article SYSTEM "https://jats.nlm.nih.gov/articleauthoring/1.4/JATS-articleauthoring1-4-mathml3.dtd">',
    '<!DOCTYPE article SYSTEM "https://example.test/evil.dtd">',
    $jats
);
$unsafeJatsBuild = buildManifest('jats', 'application/xml', 'article.jats.xml', $unsafeJats);
expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'jats',
        'application/xml',
        'article.jats.xml',
        base64_encode($unsafeJats),
        $unsafeJatsBuild,
        'manuscript-1'
    ),
    'Unexpected JATS DTD accepted'
);

$entityJats = str_replace(
    '<article dtd-version="1.4"',
    '<!ENTITY xxe "bad"><article dtd-version="1.4"',
    $jats
);
$entityBuild = buildManifest('jats', 'application/xml', 'article.jats.xml', $entityJats);
expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'jats',
        'application/xml',
        'article.jats.xml',
        base64_encode($entityJats),
        $entityBuild,
        'manuscript-1'
    ),
    'JATS entity declaration accepted'
);

$brokenPdf = "%PDF-1.7\nno eof";
$brokenPdfBuild = buildManifest('pdf-print', 'application/pdf', 'broken.pdf', $brokenPdf);
expectInvalid(
    fn() => PublicationArtifactDocument::validateTransfer(
        'pdf-print',
        'application/pdf',
        'broken.pdf',
        base64_encode($brokenPdf),
        $brokenPdfBuild,
        'manuscript-1'
    ),
    'Incomplete PDF accepted'
);

if (
    PublicationArtifactDocument::path('study', 'hu', 'jats') !==
        PublicationArtifactDocument::path('study', 'hu', 'jats') ||
    PublicationArtifactDocument::path('study', 'hu', 'jats') ===
        PublicationArtifactDocument::path('study', 'en', 'jats') ||
    PublicationArtifactDocument::path('study', 'hu', 'jats') ===
        PublicationArtifactDocument::path('study', 'hu', 'pdf-print')
) {
    throw new RuntimeException('Publication artifact galley identity is unstable');
}

$formats = PublicationArtifactDocument::formats(false);
$htmlFormat = array_values(array_filter($formats, fn(array $item): bool => $item['id'] === 'html'))[0] ?? null;
if (!$htmlFormat || $htmlFormat['available'] !== false) {
    throw new RuntimeException('HTML reader availability was not reflected in capabilities');
}

echo "Publication artifact document checks passed\n";

function epubFixture(bool $active = false, bool $rich = false, bool $broken = false): string
{
    $tmp = tmpfile();
    $zip = new ZipArchive();
    $zip->open(stream_get_meta_data($tmp)['uri'], ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $entries = [
        'mimetype' => 'application/epub+zip',
        'META-INF/container.xml' => '<container xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="EPUB/package.opf" media-type="application/oebps-package+xml"/></rootfiles></container>',
        'EPUB/package.opf' => '<package xmlns="http://www.idpf.org/2007/opf" version="3.0"><manifest><item id="article" href="article.xhtml" media-type="application/xhtml+xml"/><item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/><item id="css" href="styles.css" media-type="text/css"/></manifest><spine><itemref idref="article"/></spine></package>',
        'EPUB/nav.xhtml' => '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>Contents</title></head><body><nav><ol><li><a href="article.xhtml#sec-one">One</a></li></ol></nav></body></html>',
        'EPUB/article.xhtml' => '<html xmlns="http://www.w3.org/1999/xhtml"><head><title>Book</title></head><body><section id="sec-one"><p>Text</p></section>' . ($rich ? '<p><em>Emphasis</em><sup><a role="doc-noteref" href="#note-one">1</a></sup></p><table><tbody><tr><td>Data</td></tr></tbody></table><ol><li id="note-one">Note</li></ol>' : '') . ($broken ? '<a href="#missing">Broken</a>' : '') . ($active ? '<script>bad()</script>' : '') . '</body></html>',
        'EPUB/styles.css' => 'body{font-family:serif}',
    ];
    foreach ($entries as $name => $value) {
        $zip->addFromString($name, $value);
        $zip->setCompressionName($name, ZipArchive::CM_STORE);
    }
    $zip->close();
    $bytes = file_get_contents(stream_get_meta_data($tmp)['uri']);
    fclose($tmp);
    return $bytes;
}

$epub = epubFixture();
$epubBuild = buildManifest('epub', 'application/epub+zip', 'article.epub', $epub);
PublicationArtifactDocument::validateTransfer('epub', 'application/epub+zip', 'article.epub', base64_encode($epub), $epubBuild, 'manuscript-1');
$richEpub = epubFixture(false, true);
PublicationArtifactDocument::validateTransfer('epub', 'application/epub+zip', 'rich.epub', base64_encode($richEpub),
    buildManifest('epub', 'application/epub+zip', 'rich.epub', $richEpub), 'manuscript-1');
$brokenEpub = epubFixture(false, true, true);
expectInvalid(fn() => PublicationArtifactDocument::validateTransfer('epub', 'application/epub+zip', 'broken.epub', base64_encode($brokenEpub),
    buildManifest('epub', 'application/epub+zip', 'broken.epub', $brokenEpub), 'manuscript-1'), 'Broken internal EPUB link accepted');
$activeEpub = epubFixture(true);
expectInvalid(fn() => PublicationArtifactDocument::validateTransfer('epub', 'application/epub+zip', 'article.epub', base64_encode($activeEpub),
    buildManifest('epub', 'application/epub+zip', 'article.epub', $activeEpub), 'manuscript-1'), 'Active EPUB accepted');
expectInvalid(fn() => PublicationArtifactDocument::validateTransfer('epub', 'application/epub+zip', 'article.epub', base64_encode($pdf),
    buildManifest('epub', 'application/epub+zip', 'article.epub', $pdf), 'manuscript-1'), 'Non-EPUB accepted');
