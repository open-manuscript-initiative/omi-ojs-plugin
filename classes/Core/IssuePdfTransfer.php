<?php
namespace APP\plugins\generic\studioIntegration\classes\Core;

use APP\file\IssueFileManager;
use Illuminate\Support\Facades\DB;
use PKP\core\Core;
use PKP\db\DAORegistry;
use PKP\file\TemporaryFile;
use PKP\file\TemporaryFileManager;

final class IssuePdfTransfer
{
    public static function handle(array $data): array
    {
        $issueId = (int)$data['issueId'];
        $journalId = (int)$data['contextId'];
        $locale = $data['locale'];
        $artifact = null;
        if ($data['action'] === 'transfer') {
            try {
                $artifact = PublicationArtifactDocument::validateTransfer('pdf-print', 'application/pdf',
                    $data['fileName'], $data['artifactBase64'], $data['build'], $data['manuscriptId']);
            } catch (\InvalidArgumentException $error) {
                abort(422, $error->getMessage());
            }
        }

        $newPath = null;
        $oldFileId = null;
        try {
            $result = DB::transaction(function () use ($data, $issueId, $journalId, $locale, $artifact, &$newPath, &$oldFileId) {
                $issue = DB::table('issues')->where('issue_id', $issueId)->where('journal_id', $journalId)->lockForUpdate()->first();
                if (!$issue || $issue->published) {
                    abort(409, 'The planned issue is missing or already published.');
                }
                $manager = new IssueFileManager($issueId);
                $dao = DAORegistry::getDAO('IssueGalleyDAO');
                $key = 'omi-issue-pdf-' . $issueId . '-' . $locale;
                $galley = $dao->getByPubId('publisher-id', $key, $issueId);
                $digest = null;
                if ($galley) {
                    if ($galley->getLocale() !== $locale) {
                        abort(409, 'The existing issue PDF language changed.');
                    }
                    $path = $manager->getFilesDir() . $manager->contentTypeToPath($galley->getContentType()) . '/' . $galley->getServerFileName();
                    $digest = is_readable($path) ? hash_file('sha256', $path) : false;
                    if (!$digest) {
                        abort(409, 'The existing issue PDF cannot be verified.');
                    }
                }
                $state = hash('sha256', json_encode([$key, $galley?->getId(), $galley?->getFileId(), $digest]));
                $target = ['protocol' => 'omi-issue-pdf/1', 'installationId' => $data['installationId'],
                    'contextId' => $journalId, 'issueId' => $issueId, 'locale' => $locale, 'published' => false];
                if (!$artifact) {
                    return $target + ['state' => $state];
                }
                if (!hash_equals($data['expectedState'], $state)) {
                    abort(409, 'The issue PDF changed. Inspect it again.');
                }
                if ($digest !== $artifact['sha256']) {
                    $tempManager = new TemporaryFileManager();
                    $dir = $tempManager->getBasePath();
                    if (!is_dir($dir)) {
                        $tempManager->mkdirtree($dir);
                    }
                    $tempPath = tempnam($dir, 'omi');
                    if (!$tempPath) {
                        throw new \RuntimeException('Could not allocate issue PDF.');
                    }
                    try {
                        $temp = new TemporaryFile();
                        $temp->setServerFileName(basename($tempPath));
                        if (realpath($temp->getFilePath()) !== realpath($tempPath) ||
                            file_put_contents($tempPath, $artifact['bytes']) !== strlen($artifact['bytes'])) {
                            throw new \RuntimeException('Could not stage issue PDF.');
                        }
                        $temp->setFileType('application/pdf');
                        $temp->setFileSize(strlen($artifact['bytes']));
                        $temp->setOriginalFileName($artifact['fileName']);
                        $temp->setDateUploaded(Core::getCurrentDate());
                        $file = $manager->fromTemporaryFile($temp);
                        if (!$file) {
                            throw new \RuntimeException('Could not store issue PDF.');
                        }
                        $newPath = $manager->getFilesDir() . $manager->contentTypeToPath($file->getContentType()) . '/' . $file->getServerFileName();
                        if ($galley) {
                            $oldFileId = $galley->getFileId();
                            $galley->setFileId($file->getId());
                            $dao->updateObject($galley);
                        } else {
                            $galley = $dao->newDataObject();
                            $galley->setIssueId($issueId);
                            $galley->setFileId($file->getId());
                            $galley->setLabel('PDF');
                            $galley->setLocale($locale);
                            $galley->setStoredPubId('publisher-id', $key);
                            $dao->insertObject($galley);
                        }
                    } finally {
                        unlink($tempPath);
                    }
                }
                return $target + ['issueGalleyId' => (int)$galley->getId(), 'issueFileId' => (int)$galley->getFileId(),
                    'sha256' => $artifact['sha256'], 'buildId' => $artifact['buildId']];
            });
        } catch (\Throwable $error) {
            if ($newPath && is_file($newPath)) {
                unlink($newPath);
            }
            throw $error;
        }
        if ($oldFileId) {
            (new IssueFileManager($issueId))->deleteById($oldFileId);
        }
        return $result;
    }
}
