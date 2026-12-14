<?php
namespace APP\plugins\generic\studioIntegration\classes\Core;

use APP\core\Application;
use APP\facades\Repo;
use PKP\submissionFile\SubmissionFile;

/** Runs only from OJS ArticleHandler::download, after its access and dependent-file checks. */
final class JatsImageDownload
{
    /** Null leaves unrelated downloads to OJS. Managed images always fail closed on corruption. */
    public static function inspect($request, $article, $galley, $submissionFileId): ?array
    {
        if (!$galley || !preg_match('/^omi-jats-[a-f0-9]{40}$/D', (string)$galley->getData('urlPath')) ||
            !$submissionFileId || (int)$submissionFileId === (int)$galley->getData('submissionFileId')) return null;
        $context = $request->getContext();
        $sid = (int)$article->getId();
        $pid = (int)$galley->getData('publicationId');
        $proofId = (int)$galley->getData('submissionFileId');
        $file = Repo::submissionFile()->get((int)$submissionFileId, $sid);
        if (!$file) self::missing();
        $name = (string)$file->getData('name', $article->getData('locale'));
        if (!preg_match('/^omi-([a-f0-9]{64})-/', $name, $match)) self::missing();
        $publication = Repo::publication()->get($pid, $sid);
        $proof = Repo::submissionFile()->get($proofId, $sid);
        if (!$context || (int)$article->getData('contextId') !== (int)$context->getId() ||
            !$publication || (int)$publication->getData('submissionId') !== $sid ||
            !$proof || (int)$proof->getData('submissionId') !== $sid ||
            (int)$proof->getData('fileStage') !== SubmissionFile::SUBMISSION_FILE_PROOF ||
            (int)$proof->getData('assocType') !== Application::ASSOC_TYPE_REPRESENTATION ||
            (int)$proof->getData('assocId') !== (int)$galley->getId() ||
            (int)$file->getData('submissionId') !== $sid ||
            (int)$file->getData('fileStage') !== SubmissionFile::SUBMISSION_FILE_DEPENDENT ||
            (int)$file->getData('assocType') !== Application::ASSOC_TYPE_SUBMISSION_FILE ||
            (int)$file->getData('assocId') !== $proofId) self::missing();
        try {
            $image = JatsArticleImages::readStored($file, $match[1]);
            self::assertProofReference($proof, $article->getData('locale'), $match[1],
                JatsArticleImages::urlTemplate($request, $context, $sid, $pid));
            return $image;
        } catch (\Throwable) {
            // Do not hand a malformed managed SVG to OJS's generic raw download path.
            self::missing();
        }
    }

    private static function assertProofReference($proof, string $locale, string $digest, string $template): void
    {
        $store = app()->get('file');
        $path = $store->get($proof->getData('fileId'))?->path;
        $limit = PublicationArtifactDocument::definition('jats')['maxBytes'];
        $name = (string)$proof->getData('name', $locale);
        if (!$path || !preg_match('/^omi-jats-([a-f0-9]{64})\.xml$/D', $name, $match)) self::missing();
        $size = $store->fs->fileSize($path);
        if ($size < 1 || $size > $limit) self::missing();
        $xml = JatsArticleImages::boundedRead($store->fs, $path, $limit);
        if (strlen($xml) !== $size || strlen($xml) > $limit || !hash_equals($match[1], hash('sha256', $xml)) ||
            str_contains($xml, "\0") || preg_match('/<!ENTITY\b/i', $xml)) self::missing();
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $dom = new \DOMDocument();
            $dom->resolveExternals = false;
            $dom->substituteEntities = false;
            if (!$dom->loadXML($xml, LIBXML_NONET) || libxml_get_errors() || ($dom->doctype && $dom->doctype->internalSubset)) self::missing();
            $xpath = new \DOMXPath($dom);
            $xpath->registerNamespace('xlink', 'http://www.w3.org/1999/xlink');
            $expected = str_replace('OMI_IMAGE_SHA256', $digest, $template);
            foreach ($xpath->query('//*[local-name()="graphic" or local-name()="inline-graphic" or local-name()="media"]/@xlink:href') as $reference) {
                if ($reference->value === $expected) return;
            }
            self::missing();
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private static function missing(): never
    {
        throw new \Symfony\Component\HttpKernel\Exception\HttpException(404);
    }
}
