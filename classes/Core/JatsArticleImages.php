<?php
namespace APP\plugins\generic\studioIntegration\classes\Core;

use APP\core\Application;
use APP\facades\Repo;
use PKP\submissionFile\SubmissionFile;

final class JatsArticleImages
{
    public const MAX_BYTES = 25165824;
    public const MAX_IMAGES = 100;
    private const EXTENSIONS = [
        'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif',
        'image/webp' => 'webp', 'image/tiff' => 'tif', 'image/bmp' => 'bmp', 'image/svg+xml' => 'svg',
    ];

    public static function capability(): array
    {
        return ['protocol' => 'omi-jats-images/1', 'mediaTypes' => array_keys(self::EXTENSIONS),
            'maxBytes' => self::MAX_BYTES, 'maxImages' => self::MAX_IMAGES,
            'svg' => ['profile' => StaticSvgDocument::PROFILE, 'maxBytes' => StaticSvgDocument::MAX_BYTES]];
    }

    public static function urlTemplate($request, $context, int $submissionId, int $publicationId): string
    {
        return $request->getDispatcher()->url($request, Application::ROUTE_PAGE, $context->getPath(),
            'omiIntegration', 'jatsImage', [(string)$submissionId, (string)$publicationId, 'OMI_IMAGE_SHA256'], null, null, false, '');
    }

    /** Bind every supplied binary to an exact xlink:href in this publication's validated XML. */
    public static function verify(string $xml, array $items, string $template): array
    {
        if (count($items) > self::MAX_IMAGES || !array_is_list($items) || substr_count($template, 'OMI_IMAGE_SHA256') !== 1) {
            throw new \InvalidArgumentException('Invalid JATS image count or destination.');
        }
        $images = [];
        $size = 0;
        foreach ($items as $item) {
            if (!is_array($item) || array_diff(array_keys($item), ['sha256', 'mediaType', 'fileName', 'contentBase64'])) {
                throw new \InvalidArgumentException('Invalid JATS image payload.');
            }
            $digest = $item['sha256'] ?? '';
            $mediaType = $item['mediaType'] ?? '';
            $extension = is_string($mediaType) ? (self::EXTENSIONS[$mediaType] ?? null) : null;
            $name = $item['fileName'] ?? '';
            if (!$extension || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest) ||
                isset($images[$digest]) || !is_string($name) || !strlen($name) || strlen($name) > 180 ||
                preg_match('~[/\\\\\\x00-\\x1f\\x7f]~', $name)) {
                throw new \InvalidArgumentException('Invalid or duplicate JATS image.');
            }
            $encoded = $item['contentBase64'] ?? '';
            if (!is_string($encoded) || strlen($encoded) > 4 * (int)ceil(min(self::MAX_BYTES - $size, $mediaType === 'image/svg+xml' ? StaticSvgDocument::MAX_BYTES : self::MAX_BYTES) / 3)) {
                throw new \InvalidArgumentException('JATS images exceed the article size limit.');
            }
            $bytes = base64_decode($encoded, true);
            if (!$bytes || base64_encode($bytes) !== $encoded || ($size += strlen($bytes)) > self::MAX_BYTES || !hash_equals($digest, hash('sha256', $bytes))) {
                throw new \InvalidArgumentException('Invalid JATS image bytes, media type or digest.');
            }
            self::validateBytes($bytes, $mediaType);
            $images[$digest] = ['bytes' => $bytes, 'mediaType' => $mediaType, 'extension' => $extension, 'name' => 'omi-' . $digest . '-' . $name];
        }
        if (preg_match('/<!ENTITY\b/i', $xml) || str_contains($xml, "\0")) throw new \InvalidArgumentException('Unsafe JATS image declarations.');
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new \DOMDocument();
        $dom->resolveExternals = false;
        $dom->substituteEntities = false;
        try {
            if (!$dom->loadXML($xml, LIBXML_NONET) || libxml_get_errors() || ($dom->doctype && $dom->doctype->internalSubset)) {
                throw new \InvalidArgumentException('Invalid JATS image references.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('xlink', 'http://www.w3.org/1999/xlink');
        $matched = [];
        $pattern = '~^' . str_replace('OMI_IMAGE_SHA256', '([a-f0-9]{64})', preg_quote($template, '~')) . '$~D';
        foreach ($xpath->query('//*[local-name()="graphic" or local-name()="inline-graphic" or local-name()="media"]/@xlink:href') as $node) {
            $href = $node->value;
            if (preg_match($pattern, $href, $match)) {
                if (!isset($images[$match[1]])) throw new \InvalidArgumentException('JATS image is missing from this article.');
                $digest = $match[1];
                $graphic = $node->ownerElement;
                $mediaType = $images[$digest]['mediaType'];
                if (($graphic->hasAttribute('mimetype') && $graphic->getAttribute('mimetype') !== 'image') ||
                    ($graphic->hasAttribute('mime-subtype') && $graphic->getAttribute('mime-subtype') !== substr($mediaType, 6))) {
                    throw new \InvalidArgumentException('JATS image media type does not match its bytes.');
                }
            } elseif (preg_match('~^(https?://|mailto:|#)~i', $href) && stripos(rawurldecode($href), 'jatsImage') === false) {
                continue;
            } else {
                throw new \InvalidArgumentException('JATS image reference has no matching file in this article.');
            }
            $matched[$digest] = true;
        }
        if (count($matched) !== count($images)) throw new \InvalidArgumentException('Unreferenced JATS images supplied.');
        return $images;
    }

    public static function stage(array $image, string $dir): int
    {
        $tmp = tmpfile();
        try {
            if (!$tmp || fwrite($tmp, $image['bytes']) !== strlen($image['bytes'])) throw new \RuntimeException('Image staging failed.');
            return app()->get('file')->add(stream_get_meta_data($tmp)['uri'], $dir . '/' . bin2hex(random_bytes(16)) . '.' . $image['extension']);
        } finally {
            if ($tmp) fclose($tmp);
        }
    }

    public static function attach(array $images, array $fileIds, int $proofId, array $parent, $context, string $locale): void
    {
        $repo = Repo::submissionFile();
        foreach ($images as $digest => $image) {
            $params = array_merge($parent, [
                'fileId' => $fileIds[$digest], 'fileStage' => SubmissionFile::SUBMISSION_FILE_DEPENDENT,
                'assocType' => Application::ASSOC_TYPE_SUBMISSION_FILE, 'assocId' => $proofId,
                'name' => [$locale => $image['name']],
            ]);
            if ($repo->validate(null, $params, $context->getSupportedSubmissionMetadataLocales(), $locale)) {
                throw new \RuntimeException('OJS could not attach the JATS image to the article.');
            }
            $repo->add($repo->newDataObject($params));
        }
    }

    public static function attached(int $submissionId, int $proofId, string $locale): array
    {
        $files = Repo::submissionFile()->getCollector()->filterBySubmissionIds([$submissionId])
            ->filterByFileStages([SubmissionFile::SUBMISSION_FILE_DEPENDENT])->includeDependentFiles()
            ->filterByAssoc(Application::ASSOC_TYPE_SUBMISSION_FILE, [$proofId])->getMany();
        $images = [];
        foreach ($files as $file) {
            if (preg_match('/^omi-([a-f0-9]{64})-/', (string)$file->getData('name', $locale), $match)) {
                if (isset($images[$match[1]])) throw new \RuntimeException('Duplicate stored JATS image identity.');
                $images[$match[1]] = $file;
            }
        }
        return $images;
    }

    public static function confirm(array $expected, int $submissionId, int $proofId, string $locale): array
    {
        $files = self::attached($submissionId, $proofId, $locale);
        if (count($files) !== count($expected)) throw new \RuntimeException('Stored JATS image manifest differs from the confirmed article.');
        foreach ($expected as $digest => $image) {
            $file = $files[$digest] ?? null;
            if (!$file) throw new \RuntimeException('The stored JATS image is missing.');
            self::readStored($file, $digest, $image['mediaType']);
        }
        return array_keys($expected);
    }

    public static function validateBytes(string $bytes, string $mediaType): void
    {
        if ($mediaType === 'image/svg+xml') {
            StaticSvgDocument::validate($bytes);
            return;
        }
        if (!isset(self::EXTENSIONS[$mediaType]) || (@getimagesizefromstring($bytes)['mime'] ?? null) !== $mediaType) {
            throw new \InvalidArgumentException('Invalid JATS image media type.');
        }
    }

    /** Read one immutable snapshot; size checks precede allocation and digest/MIME checks precede output. */
    public static function boundedRead($filesystem, string $path, int $maxBytes): string
    {
        $stream = $filesystem->readStream($path);
        if (!is_resource($stream)) throw new \RuntimeException('Stored image cannot be read.');
        try {
            $bytes = stream_get_contents($stream, $maxBytes + 1);
            if ($bytes === false || strlen($bytes) > $maxBytes || !feof($stream)) throw new \RuntimeException('Stored content exceeds its limit.');
            return $bytes;
        } finally { fclose($stream); }
    }

    public static function readStored($file, string $digest, ?string $expectedMediaType = null): array
    {
        $store = app()->get('file');
        $stored = $store->get($file->getData('fileId'));
        $path = $stored?->path;
        $extension = $path ? strtolower(pathinfo($path, PATHINFO_EXTENSION)) : '';
        $mediaType = array_search($extension, self::EXTENSIONS, true);
        if (!$path || !$mediaType || ($expectedMediaType !== null && $mediaType !== $expectedMediaType)) {
            throw new \RuntimeException('Stored JATS image type does not match its confirmed content.');
        }
        $maxBytes = $mediaType === 'image/svg+xml' ? StaticSvgDocument::MAX_BYTES : self::MAX_BYTES;
        $size = $store->fs->fileSize($path);
        if ($size < 1 || $size > $maxBytes) throw new \RuntimeException('Stored JATS image exceeds its size limit.');
        $bytes = self::boundedRead($store->fs, $path, $maxBytes);
        if (strlen($bytes) !== $size || strlen($bytes) > $maxBytes || !hash_equals($digest, hash('sha256', $bytes))) {
            throw new \RuntimeException('The stored JATS image does not match the confirmed article.');
        }
        self::validateBytes($bytes, $mediaType);
        return ['bytes' => $bytes, 'mediaType' => $mediaType, 'sha256' => $digest, 'extension' => $extension];
    }
}
