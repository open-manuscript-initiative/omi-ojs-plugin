<?php
namespace APP\plugins\generic\studioIntegration\classes\Core;

use APP\core\Application;
use APP\facades\Repo;
use PKP\submissionFile\SubmissionFile;

final class JatsArticleImages
{
    private const MAX_BYTES = 25165824;
    private const EXTENSIONS = [
        'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif',
        'image/webp' => 'webp', 'image/tiff' => 'tif', 'image/bmp' => 'bmp',
    ];

    public static function urlTemplate($request, $context, int $submissionId, int $publicationId): string
    {
        return $request->getDispatcher()->url($request, Application::ROUTE_PAGE, $context->getPath(),
            'omiIntegration', 'jatsImage', [(string)$submissionId, (string)$publicationId, 'OMI_IMAGE_SHA256'], null, null, false, '');
    }

    /** Bind every supplied binary to an exact xlink:href in this publication's validated XML. */
    public static function verify(string $xml, array $items, string $template): array
    {
        $images = [];
        $size = 0;
        foreach ($items as $item) {
            $digest = $item['sha256'] ?? '';
            $extension = self::EXTENSIONS[$item['mediaType'] ?? ''] ?? null;
            $name = $item['fileName'] ?? '';
            if (!$extension || !is_string($digest) || !preg_match('/^[a-f0-9]{64}$/D', $digest) ||
                isset($images[$digest]) || !is_string($name) || !strlen($name) || strlen($name) > 180 ||
                preg_match('~[/\\\\\\x00-\\x1f\\x7f]~', $name)) {
                throw new \InvalidArgumentException('Invalid or duplicate JATS image.');
            }
            $encoded = $item['contentBase64'] ?? '';
            if (!is_string($encoded) || strlen($encoded) > 4 * (int)ceil((self::MAX_BYTES - $size) / 3)) {
                throw new \InvalidArgumentException('JATS images exceed the article size limit.');
            }
            $bytes = base64_decode($encoded, true);
            if (!$bytes || ($size += strlen($bytes)) > self::MAX_BYTES || hash('sha256', $bytes) !== $digest ||
                (@getimagesizefromstring($bytes)['mime'] ?? null) !== $item['mediaType']) {
                throw new \InvalidArgumentException('Invalid JATS image bytes, media type or digest.');
            }
            $images[$digest] = ['bytes' => $bytes, 'extension' => $extension, 'name' => 'omi-' . $digest . '-' . $name];
        }
        $dom = new \DOMDocument();
        if (!$dom->loadXML($xml, LIBXML_NONET)) throw new \InvalidArgumentException('Invalid JATS image references.');
        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('xlink', 'http://www.w3.org/1999/xlink');
        $matched = [];
        $pattern = '~^' . str_replace('OMI_IMAGE_SHA256', '([a-f0-9]{64})', preg_quote($template, '~')) . '$~D';
        foreach ($xpath->query('//*[local-name()="graphic" or local-name()="inline-graphic" or local-name()="media"]/@xlink:href') as $node) {
            $href = $node->value;
            if (preg_match($pattern, $href, $match)) {
                if (!isset($images[$match[1]])) throw new \InvalidArgumentException('JATS image is missing from this article.');
                $digest = $match[1];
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
            if (preg_match('/^omi-([a-f0-9]{64})-/', (string)$file->getData('name', $locale), $match)) $images[$match[1]] = $file;
        }
        return $images;
    }

    public static function confirm(array $expected, int $submissionId, int $proofId, string $locale): array
    {
        $files = self::attached($submissionId, $proofId, $locale);
        $store = app()->get('file');
        foreach (array_keys($expected) as $digest) {
            $file = $files[$digest] ?? null;
            $path = $file ? $store->get($file->getData('fileId'))?->path : null;
            if (!$path || hash('sha256', $store->fs->read($path)) !== $digest) {
                throw new \RuntimeException('The stored JATS image does not match the confirmed article.');
            }
        }
        return array_keys($expected);
    }
}
